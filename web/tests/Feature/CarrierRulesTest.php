<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CarrierRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Carriers → a carrier → Carrier rules (the routing side is in Routing\RouterTest). */
class CarrierRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_rules_can_be_added_changed_toggled_and_removed(): void
    {
        $admin = User::factory()->create();
        $carrier = Account::factory()->create(['is_customer' => false, 'is_vendor' => true]);

        $this->actingAs($admin)->post(route('accounts.carrier-rules.store', $carrier), [
            'name' => 'Trinidad', 'cut_digits' => '1868', 'add_digits' => '011 1868', 'enabled' => '1', 'min_length' => '', 'max_length' => '',
        ])->assertSessionHasNoErrors()->assertRedirect(route('accounts.show', $carrier));
        $rule = CarrierRule::query()->sole();
        $this->assertSame(['1868', '0111868', null, null, true], [$rule->cut_digits, $rule->add_digits, $rule->min_length, $rule->max_length, $rule->enabled]);
        $this->assertSame($carrier->carrierTrunk->id, $rule->trunk_id);

        $this->actingAs($admin)->get(route('accounts.show', $carrier))->assertInertia(fn (Assert $p) => $p
            ->where('carrier.rules.0.name', 'Trinidad')->where('carrier.rules.0.add_digits', '0111868'));

        $this->actingAs($admin)->put(route('accounts.carrier-rules.update', [$carrier, $rule]), [
            'name' => 'Support', 'cut_digits' => '611', 'add_digits' => '19058507060', 'enabled' => '1', 'min_length' => '3', 'max_length' => '3',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['Support', '611', 3, 3], [$rule->fresh()->name, $rule->fresh()->cut_digits, $rule->fresh()->min_length, $rule->fresh()->max_length]);

        // The table's switch sends only "enabled".
        $this->actingAs($admin)->put(route('accounts.carrier-rules.update', [$carrier, $rule]), ['enabled' => false])->assertSessionHasNoErrors();
        $this->assertFalse($rule->fresh()->enabled);
        $this->assertSame('611', $rule->fresh()->cut_digits);

        $this->actingAs($admin)->delete(route('accounts.carrier-rules.destroy', [$carrier, $rule]))->assertRedirect();
        $this->assertSame(0, CarrierRule::query()->count());
    }

    public function test_bad_rules_are_refused(): void
    {
        $admin = User::factory()->create();
        $carrier = Account::factory()->create(['is_vendor' => true]);
        $post = fn (array $data) => $this->actingAs($admin)->post(route('accounts.carrier-rules.store', $carrier), ['name' => 'X', ...$data]);

        $post(['name' => ''])->assertSessionHasErrors('name');
        $post(['cut_digits' => '+1868'])->assertSessionHasErrors('cut_digits');
        $post(['add_digits' => '011${x}'])->assertSessionHasErrors('add_digits');
        $post(['min_length' => '10', 'max_length' => '3'])->assertSessionHasErrors('max_length');
        $post(['min_length' => '0'])->assertSessionHasErrors('min_length');
        $this->assertSame(0, CarrierRule::query()->count());
    }

    public function test_rules_belong_to_their_carrier(): void
    {
        $admin = User::factory()->create();
        $carrier = Account::factory()->create(['is_vendor' => true]);
        $other = Account::factory()->create(['is_vendor' => true]);
        $customer = Account::factory()->create(['is_customer' => true, 'is_vendor' => false]);
        $rule = $carrier->ensureCarrierTrunk()->carrierRules()->create(['name' => 'Mine', 'cut_digits' => '1']);

        $this->actingAs($admin)->delete(route('accounts.carrier-rules.destroy', [$other, $rule]))->assertNotFound();
        $this->actingAs($admin)->put(route('accounts.carrier-rules.update', [$other, $rule]), ['enabled' => false])->assertNotFound();
        $this->actingAs($admin)->post(route('accounts.carrier-rules.store', $customer), ['name' => 'X'])->assertNotFound();
        $this->assertTrue($rule->fresh()->enabled);
    }
}
