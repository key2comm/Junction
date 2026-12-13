<?php

namespace App\Http\Requests\Admin;

use App\Enums\AccountStatus;
use App\Enums\BillingType;
use App\Models\Account;
use App\Models\User;
use App\Support\AdminAreas;
use App\Support\AdminRole;
use App\Services\StirShaken;
use App\Support\Currencies;
use App\Support\DialCountries;
use App\Support\TaxRegions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Account validation, shared by the admin UI (as a FormRequest) and the REST
 * API (via validateData()).
 */
class AccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(self::normalise($this->all()));
    }

    public function rules(): array
    {
        return self::rulesFor($this->route('account'));
    }

    public function messages(): array
    {
        return self::messagesFor();
    }

    public function after(): array
    {
        return [
            fn (Validator $v) => self::checkRoles($v),
            fn (Validator $v) => self::checkAreas($v, $this->user(), $this->route('account')),
        ];
    }

    /** Fields that belong to the billing area: a role without billing write can't change them. */
    public const BILLING_FIELDS = ['credit_limit', 'billing_type', 'low_balance_threshold', 'tax_region', 'billing_profile_id', 'currency', 'billing_email'];

    /** Fields that belong to the routing area: a role without routing write can't change them. */
    public const ROUTING_FIELDS = [
        'sell_rate_deck_id', 'routing_plan_id', 'max_channels', 'max_cps', 'burst_channels', 'dialing_scope', 'dialing_countries',
        'intl_max_calls_hour', 'intl_max_spend_hour', 'stir_attest', 'stir_verify', 'is_customer', 'is_vendor',
    ];

    /**
     * Editing an account is open to everyone with customer access, but the
     * billing and routing fields on it follow those areas' own rules: a field
     * the user's role can't change and that comes in different is refused with
     * a message, never silently dropped.
     */
    public static function checkAreas(Validator $validator, ?User $user, ?Account $account): void
    {
        if (! $user || ! $account) {
            return;
        }
        $data = $validator->getData();
        foreach ([AdminAreas::BILLING => self::BILLING_FIELDS, AdminAreas::ROUTING => self::ROUTING_FIELDS] as $area => $fields) {
            if ($user->adminAccess($area) === AdminRole::WRITE) {
                continue;
            }
            foreach ($fields as $field) {
                if (array_key_exists($field, $data) && ! self::same($data[$field], $account->getAttribute($field))) {
                    $validator->errors()->add($field, "Your access level ({$user->adminRole()->label()}) can't change this: it needs {$area} access.");
                }
            }
        }
    }

    /** Are two submitted/stored values the same thing ("100.00" and 100, "" and null, lists in any order)? */
    public static function same(mixed $a, mixed $b): bool
    {
        $norm = function (mixed $v) {
            if ($v instanceof \BackedEnum) {
                $v = $v->value;
            }
            if (is_array($v)) {
                $v = array_map('strval', $v);
                sort($v);

                return $v;
            }
            if ($v === null || $v === '') {
                return null;
            }
            if (is_bool($v) || is_numeric($v)) {
                return (float) $v;
            }

            return (string) $v;
        };

        return $norm($a) === $norm($b);
    }

    /** @return array<string, mixed> */
    public static function normalise(array $input): array
    {
        $bool = fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        // The admin form sends role=customer|carrier; the API sends the two flags.
        $role = $input['role'] ?? null;

        // Dialing rules: a form that sends a scope but no countries means none.
        $dialing = array_key_exists('dialing_scope', $input) && ! isset($input['dialing_countries']) ? ['dialing_countries' => []] : [];

        // Burstable lines: empty means none (0), never "unlimited".
        $burst = array_key_exists('burst_channels', $input) && in_array($input['burst_channels'], [null, ''], true) ? ['burst_channels' => 0] : [];

        return [
            ...$dialing,
            ...$burst,
            'code' => strtoupper(trim((string) ($input['code'] ?? ''))),
            'currency' => strtoupper(trim((string) ($input['currency'] ?? Currencies::DEFAULT))),
            'is_customer' => $role !== null ? $role === 'customer' : $bool($input['is_customer'] ?? false),
            'is_vendor' => $role !== null ? $role === 'carrier' : $bool($input['is_vendor'] ?? false),
        ];
    }

    public static function rulesFor(?Account $account): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('accounts', 'code')->ignore($account)],
            'is_customer' => ['boolean'],
            'is_vendor' => ['boolean'],
            'status' => ['required', Rule::enum(AccountStatus::class)],
            'currency' => ['required', 'string', Rule::in(array_keys(Currencies::ALL))],
            'billing_type' => ['required', Rule::enum(BillingType::class)],
            'credit_limit' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'low_balance_threshold' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'timezone' => ['required', 'timezone:all'],
            'billing_email' => ['nullable', 'email', 'max:255'],
            'noc_email' => ['nullable', 'email', 'max:255'],
            'sell_rate_deck_id' => ['nullable', 'integer', Rule::exists('rate_decks', 'id')->where('kind', 'tariff')],
            'routing_plan_id' => ['nullable', 'integer', 'exists:routing_plans,id'],
            'max_channels' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_cps' => ['nullable', 'numeric', 'min:0.1', 'max:10000'],
            // Burstable lines (customers): extra concurrent calls on top of max_channels (0: none).
            'burst_channels' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            // Billing → Billing profiles (customers): the plan whose items go on their bill.
            'billing_profile_id' => ['sometimes', 'nullable', 'integer', 'exists:billing_profiles,id'],
            // Billing → Taxes: the province or state the customer is taxed in (none: no tax).
            'tax_region' => ['sometimes', 'nullable', Rule::in(array_keys(TaxRegions::all()))],
            // Dialing rules (customers): Canada/USA only, anywhere, or Canada/USA plus chosen countries.
            'dialing_scope' => ['sometimes', 'required', Rule::in(['nanp', 'international', 'countries'])],
            'dialing_countries' => ['sometimes', 'array', 'max:300'],
            'dialing_countries.*' => ['string', 'distinct', Rule::in(array_column(DialCountries::selectable(), 'code'))],
            // International fraud cap (customers): calls and spend per hour outside Canada/USA (empty: no cap).
            'intl_max_calls_hour' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'intl_max_spend_hour' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            // STIR/SHAKEN (customers; Settings → STIR/SHAKEN): sign their calls at A/B/C (null: don't), verify theirs.
            'stir_attest' => ['sometimes', 'nullable', Rule::in(StirShaken::ATTESTATIONS)],
            'stir_verify' => ['sometimes', 'required', Rule::in(StirShaken::VERIFY)],
        ];
    }

    public static function messagesFor(): array
    {
        return ['dialing_countries.*.in' => 'Unknown country.', 'code.regex' => 'Use letters, digits, dashes and underscores only.', 'currency.in' => 'Choose a currency from the list.', 'sell_rate_deck_id.exists' => 'Choose a tariff (not carrier rates).'];
    }

    public static function checkRoles(Validator $validator): void
    {
        $data = $validator->getData();
        // An account is either a customer or a carrier (vendor), never both.
        if (empty($data['is_customer']) === empty($data['is_vendor'])) {
            $validator->errors()->add('is_customer', 'Choose whether the account is a customer or a carrier.');
        }
        if (($data['dialing_scope'] ?? null) === 'countries' && empty($data['dialing_countries'])) {
            $validator->errors()->add('dialing_countries', 'Choose at least one country.');
        }
        // Without Max concurrent calls the customer has no limit, so there is nothing to burst above.
        if (array_key_exists('max_channels', $data) && in_array($data['max_channels'], [null, ''], true) && (int) ($data['burst_channels'] ?? 0) > 0) {
            $validator->errors()->add('burst_channels', 'Set Max concurrent calls first: without it there is no limit to burst above.');
        }
    }

    /** Validate plain input (REST API). Throws ValidationException. */
    public static function validateData(array $input, ?Account $account = null, ?User $by = null): array
    {
        $data = [...$input, ...self::normalise($input)];
        $validator = ValidatorFactory::make($data, self::rulesFor($account), self::messagesFor());
        $validator->after(fn (Validator $v) => self::checkRoles($v));
        $validator->after(fn (Validator $v) => self::checkAreas($v, $by, $account));

        return $validator->validate();
    }
}
