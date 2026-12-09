<?php

namespace Tests\Feature\Settings;

use App\Jobs\SyncSwitchConfig;
use App\Models\ErrorMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Settings → Error messages: what callers hear when a call to one of our DIDs is refused. */
class ErrorMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function wav(): UploadedFile
    {
        $data = str_repeat("\0", 1600);

        return UploadedFile::fake()->createWithContent('message.wav',
            'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', strlen($data)).$data);
    }

    /** What FreeSWITCH reads for a reason. */
    private function forSwitch(string $reason): array
    {
        $row = DB::selectOne('SELECT * FROM softswitch_error_message(?)', [$reason]);

        return [$row->mode, $row->file];
    }

    public function test_every_did_refusal_starts_with_its_built_in_message(): void
    {
        $this->actingAs(User::factory()->create())->get(route('error-messages.edit'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('settings/ErrorMessages')
                ->count('messages', count(ErrorMessage::REASONS))
                ->where('messages.0.reason', 'did_unassigned')->where('messages.0.sip', 404)
                ->where('messages.0.mode', 'builtin')->where('messages.0.has_file', false));
        $this->assertSame(['builtin', null], $this->forSwitch('did_unassigned'));
        // A customer's call outside its dialing rules has a message too.
        $this->assertSame(403, ErrorMessage::REASONS['destination_not_allowed']['sip']);
        $this->assertSame(['builtin', null], $this->forSwitch('destination_not_allowed'));
    }

    public function test_messages_play_on_an_answered_call_unless_set_to_early_media(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->get(route('error-messages.edit'))->assertInertia(fn (Assert $p) => $p->where('answer', true));
        $this->assertTrue((bool) DB::scalar('SELECT softswitch_error_answer()'));

        $this->actingAs($admin)->put(route('error-messages.playback'), ['answer' => '0'])->assertSessionHasNoErrors()->assertRedirect(route('error-messages.edit'));
        $this->assertFalse((bool) DB::scalar('SELECT softswitch_error_answer()'));
        $this->actingAs($admin)->get(route('error-messages.edit'))->assertInertia(fn (Assert $p) => $p->where('answer', false));

        $this->actingAs($admin)->put(route('error-messages.playback'), ['answer' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue((bool) DB::scalar('SELECT softswitch_error_answer()'));
        $this->actingAs($admin)->put(route('error-messages.playback'), ['answer' => 'maybe'])->assertSessionHasErrors('answer');
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_error_answer()', 'EXECUTE')"));
    }

    public function test_a_recording_can_be_uploaded_replaced_and_turned_off(): void
    {
        Storage::fake('local');
        Queue::fake();
        $admin = User::factory()->create();
        $update = fn (array $data) => $this->actingAs($admin)->post(route('error-messages.update', 'did_unassigned'), $data);

        // "My recording" needs one, and only a WAV will do.
        $update(['mode' => 'custom'])->assertSessionHasErrors('file');
        $update(['mode' => 'custom', 'file' => UploadedFile::fake()->createWithContent('x.wav', 'not a wav')])->assertSessionHasErrors('file');
        $update(['mode' => 'loud'])->assertSessionHasErrors('mode');

        $update(['mode' => 'custom', 'file' => $this->wav()])->assertSessionHasNoErrors()->assertRedirect(route('error-messages.edit'));
        $first = ErrorMessage::query()->findOrFail('did_unassigned')->file;
        $this->assertTrue(ErrorMessage::validName($first));
        Storage::disk('local')->assertExists(ErrorMessage::PATH."/{$first}");
        $this->assertSame(['custom', $first], $this->forSwitch('did_unassigned'));
        Queue::assertPushed(SyncSwitchConfig::class); // copies it to FreeSWITCH
        $this->actingAs($admin)->get(route('error-messages.audio', 'did_unassigned'))->assertOk()->assertHeader('Content-Type', 'audio/wav');

        // A new upload replaces the old file.
        $update(['mode' => 'custom', 'file' => $this->wav()])->assertSessionHasNoErrors();
        $second = ErrorMessage::query()->findOrFail('did_unassigned')->file;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing(ErrorMessage::PATH."/{$first}");

        // Off: the SIP error only. The recording is kept for later.
        $update(['mode' => 'off'])->assertSessionHasNoErrors();
        $this->assertSame(['off', $second], $this->forSwitch('did_unassigned'));
        $this->actingAs($admin)->get(route('error-messages.edit'))
            ->assertInertia(fn (Assert $p) => $p->where('messages.0.mode', 'off')->where('messages.0.has_file', true));

        // Only the DID refusals have messages.
        $this->actingAs($admin)->post(route('error-messages.update', 'insufficient_funds'), ['mode' => 'off'])->assertNotFound();
        $this->actingAs($admin)->get(route('error-messages.audio', 'did_banned'))->assertNotFound();
    }
}
