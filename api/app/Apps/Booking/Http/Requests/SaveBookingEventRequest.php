<?php
/**
 * @file SaveBookingEventRequest.php
 * @path app/Apps/Booking/Http/Requests/SaveBookingEventRequest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Validation of a reservation event of the administration (create and save as one
 *   whole with its weekly rules and the exceptions on dates):
 *   - the texts and the address (a slug of lower-case letters, digits and dashes, unique, never
 *     a link token - 32 hex would reach the link-only address);
 *   - the mode: `slots` needs the length of every rule, `duration` the step of the starts, the
 *     offered lengths and the end of every interval after its start (24:00 = midnight);
 *   - the capacity (in persons also the most persons of one reservation, at most the capacity),
 *     the window, the cancelling, the limit per e-mail and the form fields;
 *   - the exceptions: distinct dates, a day that is not closed needs its own times;
 *   - another mode of a saved event comes with its new times (the shape of the times differs).
 *   A field missing on a save keeps its value (`sometimes`); the create needs only the name.
 * @note The texts for the visitors come per language (`name_i18n`, `description_i18n` …,
 *   BookingEvent::TEXTS): the Czech name is required (Czech = the default language); the former
 *   single fields (`name` …) are still accepted as the Czech text (the dialog of a new event).
 * @dependencies BookingEvent, BookingLanguage, I18nText, config('booking.*').
 */

namespace App\Apps\Booking\Http\Requests;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Support\BookingLanguage;
use App\Support\I18n\I18nText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveBookingEventRequest extends FormRequest
{
    /** @description A local time "HH:MM". */
    private const TIME = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';

    /** @description The end of an interval: a time or "24:00". */
    private const END_TIME = 'regex:/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/';

    /** @description Every user with the route permission may save. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @description The rules (see the file description).
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $id = $this->route('id');
        $limit = fn (string $key, int $default) => (int) config("booking.{$key}", $default);

        $texts = [];
        foreach (BookingEvent::TEXTS as [$column, $max]) {
            $texts[$column] = ['sometimes', 'nullable', 'array', 'max:' . I18nText::MAX_LANGUAGES];
            $texts["{$column}.*"] = ['nullable', 'string', 'max:' . $max];
        }

        return $texts + [
            'name'                  => [$creating && !$this->has('name_i18n') ? 'required' : 'sometimes', 'string', 'max:160'],
            'description'           => ['sometimes', 'nullable', 'string', 'max:5000'],
            'location'              => ['sometimes', 'nullable', 'string', 'max:255'],
            'slug'                  => ['sometimes', 'string', 'max:80', 'regex:' . BookingEvent::SLUG_PATTERN, 'not_regex:' . BookingEvent::TOKEN_PATTERN,
                Rule::unique('booking_events', 'slug')->ignore($id)],
            'visibility'            => ['sometimes', Rule::in(BookingEvent::VISIBILITIES)],
            'status'                => ['sometimes', Rule::in(BookingEvent::STATUSES)],
            'pause_message'         => ['sometimes', 'nullable', 'string', 'max:500'],
            'mode'                  => ['sometimes', Rule::in(BookingEvent::MODES)],
            'capacity'              => ['sometimes', 'integer', 'min:1', 'max:' . $limit('max_capacity', 1000)],
            'capacity_unit'         => ['sometimes', Rule::in(BookingEvent::UNITS)],
            'max_persons'           => ['sometimes', 'nullable', 'integer', 'min:1', 'max:' . $limit('max_persons', 100)],
            'slot_step_minutes'     => ['sometimes', 'nullable', 'integer', 'min:5', 'max:240'],
            'durations'             => ['sometimes', 'nullable', 'array', 'max:' . $limit('max_durations', 10)],
            'durations.*'           => ['integer', 'min:5', 'max:' . $limit('max_duration_minutes', 1440)],
            'min_notice_minutes'    => ['sometimes', 'integer', 'min:0', 'max:' . $limit('max_notice_minutes', 43200)],
            'max_days_ahead'        => ['sometimes', 'integer', 'min:1', 'max:' . $limit('max_days_ahead', 730)],
            'allow_client_cancel'   => ['sometimes', 'boolean'],
            'cancel_notice_minutes' => ['sometimes', 'integer', 'min:0', 'max:' . $limit('max_notice_minutes', 43200)],
            'max_active_per_email'  => ['sometimes', 'integer', 'min:0', 'max:100'],
            'max_active_per_ip'     => ['sometimes', 'integer', 'min:0', 'max:100'],
            'field_phone'           => ['sometimes', Rule::in(BookingEvent::FIELD_STATES)],
            'field_note'            => ['sometimes', Rule::in(BookingEvent::FIELD_STATES)],
            'note_health_warning'   => ['sometimes', 'boolean'],
            'confirmation_note'     => ['sometimes', 'nullable', 'string', 'max:2000'],

            'rules'                    => ['sometimes', 'array', 'max:' . $limit('max_rules', 300)],
            'rules.*.weekday'          => ['required', 'integer', 'between:1,7'],
            'rules.*.start_time'       => ['required', 'string', self::TIME],
            'rules.*.end_time'         => ['nullable', 'string', self::END_TIME],
            'rules.*.duration_minutes' => ['nullable', 'integer', 'min:5', 'max:' . $limit('max_duration_minutes', 1440)],

            'exceptions'                       => ['sometimes', 'array', 'max:' . $limit('max_exceptions', 400)],
            'exceptions.*.date'                => ['required', 'date_format:Y-m-d', 'distinct'],
            'exceptions.*.closed'              => ['required', 'boolean'],
            'exceptions.*.note'                => ['nullable', 'string', 'max:160'],
            'exceptions.*.rules'               => ['nullable', 'array', 'max:50'],
            'exceptions.*.rules.*.start_time'       => ['required', 'string', self::TIME],
            'exceptions.*.rules.*.end_time'         => ['nullable', 'string', self::END_TIME],
            'exceptions.*.rules.*.duration_minutes' => ['nullable', 'integer', 'min:5', 'max:' . $limit('max_duration_minutes', 1440)],
        ];
    }

    /**
     * @description The checks across the fields, against the values after the save (the sent ones
     *   over the stored ones): the mode needs its parts, the persons fit the capacity, the times of
     *   every rule fit the mode, an open exception has its own times.
     * @param Validator $validator
     * @return void
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // the Czech name - the name of the event in every list and the fallback of every language
            if ($this->has('name_i18n')) {
                $czech = I18nText::clean($this->input('name_i18n'), 160)[BookingLanguage::PRIMARY] ?? '';
                if ($czech === '') {
                    $validator->errors()->add('name_i18n.' . BookingLanguage::PRIMARY, 'The Czech name is required.');
                }
            }
            $stored = $this->route('id') ? BookingEvent::query()->find($this->route('id')) : null;
            $value = fn (string $key, mixed $default = null) => $this->has($key) ? $this->input($key) : ($stored?->getAttribute($key) ?? $default);
            $mode = $value('mode', BookingEvent::MODE_SLOTS);
            // other mode = other shape of the times: the new times must come with it
            if ($stored !== null && $mode !== $stored->mode && !$this->has('rules') && $stored->rules()->exists()) {
                $validator->errors()->add('rules', 'Send the times of the new mode together with it.');
            }
            if ($stored !== null && $mode !== $stored->mode && !$this->has('exceptions') && $stored->exceptions()->where('closed', false)->exists()) {
                $validator->errors()->add('exceptions', 'Send the times of the exceptions in the new mode together with it.');
            }

            if ($mode === BookingEvent::MODE_DURATION) {
                if (!$value('slot_step_minutes')) {
                    $validator->errors()->add('slot_step_minutes', 'The step of the starts is required in this mode.');
                }
                if (empty($value('durations'))) {
                    $validator->errors()->add('durations', 'At least one length of stay is required in this mode.');
                }
            }
            if ($value('capacity_unit') === BookingEvent::UNIT_PERSONS && $value('max_persons') !== null
                && (int) $value('max_persons') > (int) $value('capacity', 1)) {
                $validator->errors()->add('max_persons', 'The most persons of one reservation cannot be more than the capacity.');
            }

            foreach ((array) $this->input('rules', []) as $i => $rule) {
                $this->checkTimes($validator, "rules.{$i}", (array) $rule, $mode);
            }
            foreach ((array) $this->input('exceptions', []) as $i => $exception) {
                if (!filter_var($exception['closed'] ?? true, FILTER_VALIDATE_BOOLEAN) && empty($exception['rules'])) {
                    $validator->errors()->add("exceptions.{$i}.rules", 'A day that is not closed needs its own times.');
                }
                foreach ((array) ($exception['rules'] ?? []) as $j => $rule) {
                    $this->checkTimes($validator, "exceptions.{$i}.rules.{$j}", (array) $rule, $mode);
                }
            }
        });
    }

    /**
     * @description One rule fits the mode: a slot has its length; an interval has its end after
     *   its start.
     * @param Validator $validator
     * @param string $key Key of the rule (for the error).
     * @param array<string, mixed> $rule
     * @param string $mode
     * @return void
     */
    private function checkTimes(Validator $validator, string $key, array $rule, string $mode): void
    {
        if ($mode === BookingEvent::MODE_SLOTS) {
            if (empty($rule['duration_minutes'])) {
                $validator->errors()->add("{$key}.duration_minutes", 'A slot needs its length.');
            }

            return;
        }
        $end = (string) ($rule['end_time'] ?? '');
        if ($end === '' || $end <= (string) ($rule['start_time'] ?? '')) {
            $validator->errors()->add("{$key}.end_time", 'The end must be after the start.');
        }
    }
}
