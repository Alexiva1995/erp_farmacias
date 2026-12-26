<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\LoginLogs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter; // <-- Importante
use Illuminate\Support\Str; // <-- Importante
use Illuminate\Validation\ValidationException; // <-- Importante
use PragmaRX\Google2FA\Google2FA;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Writer as BaconQrCodeWriter;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;

class LoginController extends Controller
{
    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = '/';
    /**
     * Create a new controller instance.
     */

    /**
     * Maneja la solicitud de login desde el frontend Vue.
     */
    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string',
            'password' => 'required|string',
        ], [
            'login.required' => 'El campo email es obligatorio.',
            'login.string' => 'El campo email debe ser texto.',
            'password.required' => 'El campo contraseña es obligatorio.',
            'password.string' => 'El campo contraseña debe ser texto.',
        ]);

        $this->ensureIsNotRateLimited($request);

        $user = User::where('email', $request->login)
            ->orWhere('username', $request->login)
            ->first();

        $currentDb = \Illuminate\Support\Facades\DB::connection()->getDatabaseName();
        $isTenancy = function_exists('tenancy') && tenancy()->initialized;
        $tenantId = ($isTenancy && function_exists('tenant')) ? tenant('id') : 'central';

        \Illuminate\Support\Facades\Log::info("[Auth Login Attempt] Host: {$request->getHost()} | DB: {$currentDb} | Tenant: {$tenantId} | Login: {$request->login} | UserFound: " . ($user ? "Yes (ID: {$user->id}, Role: {$user->role_id}, Active: {$user->is_active})" : "No"));

        if (!$user) {
            RateLimiter::hit($this->throttleKey($request));
            throw ValidationException::withMessages([
                'login' => ["El usuario o correo '{$request->login}' no existe en esta farmacia (DB: {$currentDb})."],
            ]);
        }

        if (!Hash::check($request->password, $user->password_hash)) {
            RateLimiter::hit($this->throttleKey($request));
            throw ValidationException::withMessages([
                'password' => ['La contraseña ingresada es incorrecta.'],
            ]);
        }

        if (!$user->is_active) {
            RateLimiter::hit($this->throttleKey($request));
            throw ValidationException::withMessages([
                'login' => ['Este usuario se encuentra inactivo. Contacte al administrador.'],
            ]);
        }

        RateLimiter::clear($this->throttleKey($request));

        // Permitir ingreso directo sin Google Authenticator cuando el usuario tiene 2FA desactivado
        if (($user->require_2fa ?? true) === false) {
            $remember = ((int) $user->role_id === 1) ? true : $request->filled('remember');
            Auth::login($user, $remember);
            $request->session()->regenerate();

            $productPermissions = app(\App\Services\Products\ProductPermissionService::class)->getCapabilitiesForUser($user);
            $user->setAttribute('product_permissions', $productPermissions);

            $redirect = ((int) $user->role_id === \App\Enums\RoleEnum::ASESOR_COMERCIAL->value)
                ? '/saas/my-portfolio'
                : '/dashboard';

            return response()->json([
                'success' => true,
                'two_factor' => false,
                'redirect' => $redirect,
                'user' => $user,
                'product_permissions' => $productPermissions,
            ]);
        }

        // --- INICIO DE CAMBIO IMPORTANTE ---
        $google2fa = new Google2FA();
        $needsQrSetup = empty($user->token_login);

        // Guardamos el ID del usuario en sesión para el siguiente paso (verificación 2FA)
        $request->session()->put('2fa_user_id', $user->id);

        $urlQR = null;
        if ($needsQrSetup) {
            // Generamos un secreto temporal solo para mostrar el QR
            $tempSecret = $google2fa->generateSecretKey();
            $request->session()->put('2fa_temp_secret', $tempSecret);
            $urlQR = $this->createUserUrlQR($user->email, $tempSecret);
        }

        // Retornar datos JSON con session_token cifrado para máxima resiliencia
        $sessionToken = encrypt([
            'user_id' => $user->id,
            'temp_secret' => $tempSecret ?? null,
            'time' => time(),
        ]);

        return response()->json([
            'two_factor' => true,
            'needs_qr_setup' => $needsQrSetup,
            'qr_code_url' => $urlQR,
            'qr_code_secret' => $needsQrSetup ? $tempSecret : null,
            'session_token' => $sessionToken,
        ]);
    }

    public function verify2FA(Request $request)
    {
        $request->validate([
            'code' => 'required|numeric',
        ]);

        $userId = $request->session()->get('2fa_user_id');
        $tempSecret = $request->session()->get('2fa_temp_secret');

        // Respaldo robusto: si la sesión de cookies se perdió, desencriptar el session_token firmado
        if (!$userId && $request->filled('session_token')) {
            try {
                $payload = decrypt($request->session_token);
                if (isset($payload['user_id'], $payload['time']) && (time() - $payload['time']) < 600) {
                    $userId = $payload['user_id'];
                    $tempSecret = $payload['temp_secret'] ?? null;
                }
            } catch (\Throwable) {
            }
        }

        if (!$userId || !$user = User::find($userId)) {
            return response()->json(['message' => 'Sesión inválida. Por favor, inicia sesión de nuevo.'], 401);
        }

        $google2fa = new Google2FA();
        $secretKey = $tempSecret ?: $user->token_login;

        if ($secretKey && $google2fa->verifyKey($secretKey, (string) $request->code)) {
            // Si es la primera vez, guardamos el secreto en el usuario
            if ($tempSecret || empty($user->token_login)) {
                $user->token_login = $secretKey;
                $user->save();
                $request->session()->forget('2fa_temp_secret');
            }

            // Iniciamos sesión y regeneramos la sesión
            $remember = ((int) $user->role_id === 1) ? true : $request->filled('remember');
            Auth::login($user, $remember);
            $request->session()->regenerate();
            $request->session()->forget('2fa_user_id');

            $productPermissions = app(\App\Services\Products\ProductPermissionService::class)->getCapabilitiesForUser($user);
            $user->setAttribute('product_permissions', $productPermissions);

            $redirect = ((int) $user->role_id === \App\Enums\RoleEnum::ASESOR_COMERCIAL->value)
                ? '/saas/my-portfolio'
                : '/dashboard';

            return response()->json([
                'success' => true,
                'two_factor' => false,
                'redirect' => $redirect,
                'user' => $user,
                'product_permissions' => $productPermissions,
            ]);
        }

        // CAMBIO 4: Lanzar un error de validación estándar si el código es incorrecto.
        // Esto es más limpio y consistente para que Vue lo maneje.
        throw ValidationException::withMessages([
            'code' => ['El código de verificación proporcionado no es válido.'],
        ]);
    }

    /**
     * Asegura que el intento de login no esté limitado por tasa.
     * (Reemplazo de hasTooManyLoginAttempts y sendLockoutResponse)
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureIsNotRateLimited(Request $request)
    {
        if (!RateLimiter::tooManyAttempts($this->throttleKey($request), 5)) { // 5 intentos
            return;
        }

        $seconds = RateLimiter::availableIn($this->throttleKey($request));

        throw ValidationException::withMessages([
            'login' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Obtiene la clave para el limitador de tasa.
     * (Reemplazo de throttleKey)
     */
    public function throttleKey(Request $request): string
    {
        return Str::lower($request->input('login')) . '|' . $request->ip();
    }


    /**
     * Verifica el código 2FA enviado desde el modal.
     * (Este método no cambia)
     */

    /**
     * Desconecta al usuario y devuelve una respuesta JSON.
     */
    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Sesión cerrada correctamente.']);
    }

    /**
     * Genera la URL del QR code como una imagen en base64.
     * (Este método no cambia)
     */
    private function createUserUrlQR($email, $secretKey)
    {
        $bacon = new BaconQrCodeWriter(new ImageRenderer(
            new RendererStyle(200),
            new SvgImageBackEnd()
        ));

        $qrCodeUrl = (new Google2FA())->getQRCodeUrl(
            config('app.name'),
            $email,
            $secretKey
        );

        $data = $bacon->writeString($qrCodeUrl, 'utf-8');

        return 'data:image/svg+xml;base64,' . base64_encode($data);
    }
}
