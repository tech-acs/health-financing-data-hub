<?php

namespace App\Services;

use App\Models\ApplicationInstance;
use Illuminate\Support\Facades\Config;

class InstanceContext
{
    public function current(): ?ApplicationInstance
    {
        return ApplicationInstance::query()->first();
    }

    public function isConfigured(): bool
    {
        return $this->current() !== null;
    }

    public function hydrateConfig(): ?ApplicationInstance
    {
        $instance = $this->current();

        if ($instance === null) {
            return null;
        }

        Config::set('health_financing.instance.id', $instance->instance_id);
        Config::set('health_financing.instance.country_code', $instance->country_code);
        Config::set('health_financing.instance.country_name', CountryCatalog::name($instance->country_code));
        Config::set('app.locale', $instance->default_locale);
        Config::set('app.timezone', $instance->timezone);

        date_default_timezone_set($instance->timezone);

        return $instance;
    }
}
