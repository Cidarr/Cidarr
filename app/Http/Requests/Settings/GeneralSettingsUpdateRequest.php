<?php

namespace App\Http\Requests\Settings;

use App\Enums\AuthenticationRequired;
use App\Enums\CertificateValidation;
use App\Enums\LogLevel;
use App\Enums\ProxyType;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class GeneralSettingsUpdateRequest extends FormRequest
{
    private ?User $credentials = null;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $this->credentials = User::query()->first();

        $proxyExcluded = Rule::excludeIf(! $this->boolean('proxy_enabled'));

        return [
            'instance_name' => ['sometimes', 'required', 'string', 'max:64'],
            'application_url' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'authentication_required' => ['required', Rule::enum(AuthenticationRequired::class)],
            'certificate_validation' => ['sometimes', 'required', Rule::enum(CertificateValidation::class)],
            'trusted_networks' => [
                'sometimes',
                'nullable',
                'string',
                'max:500',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || trim($value) === '' || trim($value) === '*') {
                        return;
                    }

                    foreach (Str::of($value)->explode(',') as $rawEntry) {
                        $entry = trim($rawEntry);

                        if ($entry === '') {
                            continue;
                        }

                        if (! $this->isValidIpOrCidr($entry)) {
                            $fail("'{$entry}' is not a valid IP address or CIDR range.");

                            return;
                        }
                    }
                },
            ],
            'log_level' => ['sometimes', 'required', Rule::enum(LogLevel::class)],
            'log_retention_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:365'],
            'backup_interval_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:7'],
            'backup_retention_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:90'],
            'proxy_enabled' => ['sometimes', 'boolean'],
            'proxy_type' => [$proxyExcluded, 'sometimes', 'required', Rule::enum(ProxyType::class)],
            'proxy_hostname' => [$proxyExcluded, 'sometimes', 'nullable', 'required_if_accepted:proxy_enabled', 'string', 'max:255'],
            'proxy_port' => [$proxyExcluded, 'sometimes', 'nullable', 'required_if_accepted:proxy_enabled', 'integer', 'min:1', 'max:65535'],
            'proxy_username' => [$proxyExcluded, 'sometimes', 'nullable', 'string', 'max:255'],
            'proxy_password' => [$proxyExcluded, 'sometimes', 'nullable', 'string', 'max:255'],
            'clear_proxy_password' => [$proxyExcluded, 'sometimes', 'boolean'],
            'proxy_bypass_filter' => [$proxyExcluded, 'sometimes', 'nullable', 'string', 'max:500'],
            'proxy_bypass_local_addresses' => [$proxyExcluded, 'sometimes', 'boolean'],
            'username' => [
                Rule::excludeIf($this->usesExternalAuthentication()),
                'required',
                'string',
                'max:255',
                Rule::unique('users')->ignore($this->credentials),
            ],
            'password' => [
                Rule::excludeIf($this->usesExternalAuthentication()),
                Rule::requiredIf($this->credentials === null),
                'nullable',
                'string',
                Password::default(),
                'confirmed',
            ],
        ];
    }

    public function usesExternalAuthentication(): bool
    {
        return $this->enum('authentication_required', AuthenticationRequired::class) === AuthenticationRequired::External;
    }

    public function credentials(): ?User
    {
        return $this->credentials;
    }

    private function isValidIpOrCidr(string $entry): bool
    {
        if (! Str::contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        $parts = Str::of($entry)->explode('/');

        if ($parts->count() !== 2) {
            return false;
        }

        $ip = $parts[0];
        $prefix = $parts[1];

        if (! ctype_digit($prefix)) {
            return false;
        }

        $prefixInt = (int) $prefix;

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 32;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 128;
        }

        return false;
    }
}
