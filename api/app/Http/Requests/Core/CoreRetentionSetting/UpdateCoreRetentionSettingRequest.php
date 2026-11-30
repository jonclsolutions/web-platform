<?php
/**
 * @file UpdateCoreRetentionSettingRequest.php
 * @path app/Http/Requests/Core/CoreRetentionSetting/UpdateCoreRetentionSettingRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validates the retention periods of the personal data: a list of
 * `{data_key, retention_days}` - the key one of CoreRetentionSetting::defaults(), the period
 * MIN_DAYS-MAX_DAYS days or null (automatic deletion off). The audit logs (2026-11-30, LG-01 /
 * LG-05) always have a period of at least AUDIT_LOGS_MIN_DAYS - they cannot be switched off.
 * @dependencies CoreRetentionSetting, RetentionPurgeService::AUDIT_LOGS.
 */

namespace App\Http\Requests\Core\CoreRetentionSetting;

use App\Models\Core\CoreRetentionSetting;
use App\Services\Retention\RetentionPurgeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCoreRetentionSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Authorization: middleware 'permission:core-legal-config-update'.
    }

    public function rules(): array
    {
        return [
            'settings'                  => ['required', 'array', 'min:1'],
            'settings.*.data_key'       => ['required', 'string', 'distinct', Rule::in(array_keys(CoreRetentionSetting::defaults()))],
            'settings.*.retention_days' => ['present', 'nullable', 'integer', 'min:' . CoreRetentionSetting::MIN_DAYS, 'max:' . CoreRetentionSetting::MAX_DAYS],
        ];
    }

    /**
     * @description The audit logs: a period is required and at least AUDIT_LOGS_MIN_DAYS.
     * @param \Illuminate\Validation\Validator $validator
     * @return void
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            foreach ((array) $this->input('settings', []) as $index => $item) {
                if (!is_array($item) || ($item['data_key'] ?? null) !== RetentionPurgeService::AUDIT_LOGS) {
                    continue;
                }
                $days = $item['retention_days'] ?? null;
                if (!is_int($days) && !(is_string($days) && ctype_digit($days))) {
                    $validator->errors()->add("settings.{$index}.retention_days", 'The audit logs cannot be kept without a period.');
                } elseif ((int) $days < CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS) {
                    $validator->errors()->add("settings.{$index}.retention_days", 'The audit logs are kept at least ' . CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS . ' days.');
                }
            }
        });
    }
}
