<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CarrierRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Carriers → a carrier → Carrier rules: change the number sent to this carrier
 * (e.g. 611 → a support number, or 1868… → 0111868…). The call path reads
 * them live (softswitch_route()), so a change applies to the next call.
 */
class CarrierRuleController extends Controller
{
    public function store(Request $request, Account $account): RedirectResponse
    {
        abort_unless($account->is_vendor, 404);
        $rule = $account->ensureCarrierTrunk()->carrierRules()->create($this->validated($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => "Carrier rule {$rule->name} added."]);

        return to_route('accounts.show', $account);
    }

    public function update(Request $request, Account $account, CarrierRule $carrierRule): RedirectResponse
    {
        $this->owned($account, $carrierRule);
        if ($request->has('name')) {
            $carrierRule->update($this->validated($request));
            $done = 'updated';
        } else { // the table's on/off switch sends only "enabled"
            $carrierRule->update(['enabled' => $request->boolean('enabled')]);
            $done = $carrierRule->enabled ? 'enabled' : 'disabled';
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => "Carrier rule {$carrierRule->name} {$done}."]);

        return to_route('accounts.show', $account);
    }

    public function destroy(Account $account, CarrierRule $carrierRule): RedirectResponse
    {
        $this->owned($account, $carrierRule);
        $carrierRule->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => "Carrier rule {$carrierRule->name} removed."]);

        return to_route('accounts.show', $account);
    }

    private function owned(Account $account, CarrierRule $rule): void
    {
        abort_unless($rule->trunk?->account_id === $account->id, 404);
    }

    private function validated(Request $request): array
    {
        $request->merge([
            'enabled' => $request->boolean('enabled'),
            'name' => trim((string) $request->input('name')),
            'cut_digits' => preg_replace('/\s+/', '', (string) $request->input('cut_digits')),
            'add_digits' => preg_replace('/\s+/', '', (string) $request->input('add_digits')),
            'min_length' => $request->input('min_length') === '' ? null : $request->input('min_length'),
            'max_length' => $request->input('max_length') === '' ? null : $request->input('max_length'),
        ]);
        $data = $request->validate([
            'enabled' => ['boolean'],
            'name' => ['required', 'string', 'max:100'],
            // Dialled numbers reach routing as digits only, so only digits can match.
            'cut_digits' => ['nullable', 'string', 'regex:/^[0-9]{0,32}$/'],
            // 32 characters in all, a leading + included (the column's size).
            'add_digits' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9#*]*$/'],
            'min_length' => ['nullable', 'integer', 'min:1', 'max:32'],
            'max_length' => ['nullable', 'integer', 'min:1', 'max:32', 'gte:min_length'],
        ], [
            'name.required' => 'Give the rule a name, e.g. Support or Trinidad.',
            'cut_digits.regex' => 'Cut takes digits only (up to 32): the start of the number as dialled, e.g. 1868.',
            'add_digits.regex' => 'Add takes digits, # and *, optionally starting with +.',
            'add_digits.max' => 'Add can be at most 32 characters, a leading + included.',
            'max_length.gte' => 'Max length can\'t be less than min length.',
        ]);

        return [...$data, 'cut_digits' => $data['cut_digits'] ?? '', 'add_digits' => $data['add_digits'] ?? ''];
    }
}
