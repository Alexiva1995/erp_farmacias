<?php

declare(strict_types=1);

namespace App\Services\Configuration;

use App\Contracts\Repositories\GeneralSettingRepositoryInterface;
use App\Models\GeneralSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class GeneralSettingService
{
    /**
     * @var GeneralSettingRepositoryInterface
     */
    protected $repository;

    /**
     * Constructor del servicio.
     *
     * @param GeneralSettingRepositoryInterface $repository
     */
    public function __construct(GeneralSettingRepositoryInterface $repository)
    {
        $this->repository = $repository;
    }

    /**
     * Obtener la configuración general.
     *
     * @return GeneralSetting
     */
    public function getSettings(): GeneralSetting
    {
        return $this->repository->getSettings();
    }

    /**
     * Actualizar la configuración, manejando la subida de archivos.
     *
     * @param array $data
     * @return GeneralSetting
     */
    public function updateSettings(array $data): GeneralSetting
    {
        if (isset($data['app_logo']) && $data['app_logo'] instanceof UploadedFile) {
            $data['app_logo'] = $this->uploadFile($data['app_logo'], 'branding');
        }

        if (isset($data['app_favicon']) && $data['app_favicon'] instanceof UploadedFile) {
            $data['app_favicon'] = $this->uploadFile($data['app_favicon'], 'branding');
        }

        if (isset($data['app_signature_stamp']) && $data['app_signature_stamp'] instanceof UploadedFile) {
            $data['app_signature_stamp'] = $this->uploadFile($data['app_signature_stamp'], 'branding');
        }

        if (isset($data['hero_image']) && $data['hero_image'] instanceof UploadedFile) {
            $data['hero_image'] = $this->uploadFile($data['hero_image'], 'branding');
        }

        if (isset($data['section2_image']) && $data['section2_image'] instanceof UploadedFile) {
            $data['section2_image'] = $this->uploadFile($data['section2_image'], 'branding');
        }

        if (isset($data['section3_image']) && $data['section3_image'] instanceof UploadedFile) {
            $data['section3_image'] = $this->uploadFile($data['section3_image'], 'branding');
        }

        if (isset($data['enabled_telegram_views']) && is_array($data['enabled_telegram_views'])) {
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('telegram_commands')) {
                    $allModules = ['generales', 'farmacia', 'restaurante', 'cosmeticos', 'alquileres'];
                    foreach ($allModules as $mod) {
                        if (!in_array($mod, $data['enabled_telegram_views'], true)) {
                            \App\Models\TelegramCommand::where('module', $mod)->update(['is_active' => false]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Registro silencioso seguro si las tablas no existen
            }
        }

        // Normalizar campos del formulario de productos conservando 'name' como base
        if (array_key_exists('product_form_fields', $data) && is_array($data['product_form_fields'])) {
            $fields = array_values(array_unique(array_filter(
                array_map(static fn ($field) => is_string($field) ? trim($field) : '', $data['product_form_fields']),
                static fn (string $field) => $field !== ''
            )));
            if (!in_array('name', $fields, true)) {
                array_unshift($fields, 'name');
            }
            $data['product_form_fields'] = $fields;
        }

        // Normalizar tipos de producto habilitados a valores únicos no vacíos
        if (array_key_exists('enabled_product_types', $data) && is_array($data['enabled_product_types'])) {
            $data['enabled_product_types'] = array_values(array_unique(array_filter(
                array_map(static fn ($type) => is_string($type) ? trim($type) : '', $data['enabled_product_types']),
                static fn (string $type) => $type !== ''
            )));
        }

        $updated = $this->repository->updateSettings($data);

        // Invalidar cachés operativas tras actualizar configuración
        Cache::forget('general_settings');
        Cache::forget('bootstrap_config');
        Cache::forget('branding_settings');

        return $updated;
    }

    /**
     * Subir un archivo al almacenamiento público y retornar la ruta relativa.
     *
     * @param UploadedFile $file
     * @param string $folder
     * @return string
     */
    protected function uploadFile(UploadedFile $file, string $folder): string
    {
        return $file->store($folder, 'public');
    }
}
