<?php

declare(strict_types=1);

namespace App\Services\Growth;

use Closure;
use InvalidArgumentException;

/**
 * Valida URLs del servidor MCP aplicando defensa anti-SSRF estricta.
 */
class McpUrlValidator
{
    /**
     * Resolver DNS personalizable (inyectable en pruebas).
     *
     * @var Closure(string): array<int, string>|null
     */
    protected ?Closure $dnsResolver;

    /**
     * @param Closure(string): array<int, string>|null $dnsResolver
     */
    public function __construct(?Closure $dnsResolver = null)
    {
        $this->dnsResolver = $dnsResolver;
    }

    /**
     * Verifica si la URL cumple con las reglas anti-SSRF y retorna un mensaje de error si falla.
     */
    public function validate(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return 'La URL del servidor MCP no puede estar vacía.';
        }

        $parsed = parse_url($trimmed);
        if ($parsed === false || empty($parsed['scheme']) || empty($parsed['host'])) {
            return 'La URL del servidor MCP no tiene un formato válido.';
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return 'La URL del servidor MCP no debe incluir credenciales embebidas.';
        }

        $scheme = strtolower((string) $parsed['scheme']);
        $isLocalEnv = app()->environment('local');

        if ($scheme === 'http' && !$isLocalEnv) {
            return 'Solo se permiten URLs con esquema https:// en este entorno.';
        }

        if (!in_array($scheme, ['https', 'http'], true)) {
            return 'Esquema de URL no permitido. Utilice https://.';
        }

        $rawHost = strtolower(trim((string) $parsed['host']));
        $host = trim($rawHost, '[]');

        if ($host === '' || $this->isForbiddenHostname($host)) {
            return 'El host de la URL MCP está bloqueado por seguridad anti-SSRF.';
        }

        // Si el host ya es una IP literal, validarla directamente
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!$this->isPublicIp($host)) {
                return 'No se permiten direcciones IP privadas, loopback o reservadas en la URL MCP.';
            }

            return null;
        }

        // Resolver DNS antes de permitir cualquier petición HTTP saliente
        $resolvedIps = $this->resolveHostIps($host);
        if ($resolvedIps === []) {
            return 'No se pudo resolver el DNS del host del servidor MCP.';
        }

        foreach ($resolvedIps as $ip) {
            if (!$this->isPublicIp($ip)) {
                return 'El host del servidor MCP resuelve a una IP privada, loopback o reservada.';
            }
        }

        return null;
    }

    /**
     * Lanza InvalidArgumentException si la URL no pasa la validación anti-SSRF.
     */
    public function assertSafeUrl(string $url): void
    {
        $error = $this->validate($url);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
    }

    /**
     * Rechaza nombres de host locales o internos conocidos.
     */
    protected function isForbiddenHostname(string $host): bool
    {
        if (in_array($host, ['localhost', 'localhost.localdomain', '0.0.0.0', '::1'], true)) {
            return true;
        }

        return str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal');
    }

    /**
     * Determina si una dirección IP es pública (rechaza privadas, loopback, link-local y reservadas).
     */
    protected function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * Resuelve las direcciones IPv4 e IPv6 asociadas a un nombre de dominio.
     *
     * @return array<int, string>
     */
    protected function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            return array_values(array_filter(
                ($this->dnsResolver)($host),
                static fn (mixed $ip): bool => is_string($ip) && $ip !== ''
            ));
        }

        $ips = [];

        $ipv4List = @gethostbynamel($host);
        if (is_array($ipv4List)) {
            foreach ($ipv4List as $ip) {
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip']) && is_string($record['ip'])) {
                        $ips[] = $record['ip'];
                    }
                    if (!empty($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
