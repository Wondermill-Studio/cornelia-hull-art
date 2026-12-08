<?php

namespace Tests\Feature\Photos;

use App\Actions\People\RevokeAccess;
use App\Enums\RevocationReason;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\User;
use App\Photos\Upload\UploadTickets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Photos\WorksWithPhotos;
use Tests\TestCase;

/**
 * The upload ticket is the whole authority of the session-less upload
 * route: it must work for exactly one person, one record and one upload,
 * for a short time, and only while she may still do it.
 */
class UploadTicketTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithPhotos;

    private User $editor;

    private Artwork $piece;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPhotos();
        $this->editor = User::factory()->editor()->create();
        $this->piece = Artwork::factory()->create();
    }

    private function assertRefused(string $ticket, int $status = 403, string $reason = 'ticket'): void
    {
        $this->sendFile($ticket, $this->samples->jpeg())
            ->assertStatus($status)
            ->assertJsonPath('outcome', 'ticket_refused')
            ->assertJsonPath('reason', $reason);

        $this->assertSame(0, Photograph::withTrashed()->count());
        $this->assertSame([], $this->originals()->allFiles());
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function tamper(string $ticket, callable $change): string
    {
        [$payload, $signature] = explode('.', $ticket);
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);

        return rtrim(strtr(base64_encode((string) json_encode($change($claims))), '+/', '-_'), '=').'.'.$signature;
    }

    public function test_no_ticket_or_a_malformed_one_is_refused(): void
    {
        foreach (['', 'nonsense', 'a.b', 'a.b.c', str_repeat('x', 3000)] as $ticket) {
            $this->assertRefused($ticket);
        }

        $this->withHeaders(['Accept' => 'application/json'])
            ->post('/uploads/photos', ['file' => UploadedFile::fake()->image('a.jpg')])
            ->assertForbidden();
    }

    public function test_changing_what_the_ticket_says_breaks_it(): void
    {
        $other = Artwork::factory()->create();
        $intruder = User::factory()->editor()->create();
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        // Another record, another person, another upload, more time: each refused.
        $this->assertRefused($this->tamper($ticket, fn (array $c) => [...$c, 'o' => $other->id]));
        $this->assertRefused($this->tamper($ticket, fn (array $c) => [...$c, 'u' => $intruder->id]));
        $this->assertRefused($this->tamper($ticket, fn (array $c) => [...$c, 'k' => 'page']));
        $this->assertRefused($this->tamper($ticket, fn (array $c) => [...$c, 'id' => (string) Str::uuid()]));
        $this->assertRefused($this->tamper($ticket, fn (array $c) => [...$c, 'x' => $c['x'] + 86400]));
    }

    public function test_a_ticket_signed_with_another_key_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertRefused($ticket);
    }

    public function test_a_ticket_acts_only_for_the_person_it_was_issued_to(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];
        $someoneElse = User::factory()->administrator()->create();

        // Whoever else is signed in in this browser changes nothing.
        $this->actingAs($someoneElse);
        $photo = Photograph::query()->findOrFail($this->sendFile($ticket, $this->samples->jpeg())->assertCreated()->json('photo.id'));

        $this->assertSame($this->editor->id, $photo->uploaded_by);
    }

    public function test_a_ticket_is_for_one_record_only(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $photo = Photograph::query()->findOrFail($this->sendFile($ticket, $this->samples->jpeg())->assertCreated()->json('photo.id'));

        $this->assertSame($this->piece->id, $photo->artwork_id);
        $this->assertSame(1, Photograph::query()->count());
    }

    public function test_an_expired_ticket_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $this->travel((int) config('photos.upload.ticket_seconds') + 1)->seconds();

        $this->assertRefused($ticket);
    }

    public function test_a_ticket_still_works_just_before_it_expires(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $this->travel((int) config('photos.upload.ticket_seconds') - 5)->seconds();

        $this->sendFile($ticket, $this->samples->jpeg())->assertCreated();
    }

    public function test_a_ticket_of_a_person_turned_off_since_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $this->editor->forceFill(['disabled_at' => now()])->save();

        $this->assertRefused($ticket, 403, 'not_allowed');
    }

    public function test_a_ticket_of_a_person_who_lost_the_permission_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $this->editor->syncRoles([]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertRefused($ticket, 403, 'not_allowed');
    }

    public function test_a_ticket_of_a_person_without_a_second_step_now_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $this->editor->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        $this->assertRefused($ticket, 403, 'not_allowed');
    }

    public function test_a_ticket_dies_when_her_access_is_revoked(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        // What a new password, an owner's reset and the like do.
        app(RevokeAccess::class)($this->editor, RevocationReason::PasswordChanged, actor: $this->editor);

        $this->assertRefused($ticket, 403, 'not_allowed');
    }

    public function test_a_ticket_dies_when_her_password_changes(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $this->editor->forceFill(['password' => 'a-completely-new-password'])->save();

        $this->assertRefused($ticket, 403, 'not_allowed');
    }

    public function test_a_ticket_for_a_piece_trashed_since_is_refused(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];

        $this->piece->delete();

        $this->assertRefused($ticket, 422, 'owner_gone');
    }

    public function test_tickets_need_the_permission_for_that_kind_of_record_and_a_signed_in_person(): void
    {
        $nobody = User::factory()->create();
        $page = Page::factory()->create();
        $body = ['upload_id' => (string) Str::uuid()];

        $this->actingAs($nobody)->postJson("/studio/artwork/{$this->piece->id}/photos/tickets", $body)->assertForbidden();
        $this->actingAs($nobody)->postJson("/studio/pages/{$page->id}/photos/tickets", $body)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson("/studio/artwork/{$this->piece->id}/photos/tickets", $body)->assertUnauthorized();

        $this->actingAs($this->editor)->postJson("/studio/pages/{$page->id}/photos/tickets", $body)
            ->assertOk()
            ->assertJsonPath('header', UploadTickets::HEADER)
            ->assertJsonPath('upload_url', route('photo-uploads.store'));
    }

    public function test_a_ticket_for_a_piece_in_the_trash_is_not_issued(): void
    {
        $this->piece->delete();

        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$this->piece->id}/photos/tickets", ['upload_id' => (string) Str::uuid()])
            ->assertNotFound();
    }

    public function test_the_upload_id_must_be_a_uuid(): void
    {
        $this->actingAs($this->editor)
            ->postJson("/studio/artwork/{$this->piece->id}/photos/tickets", ['upload_id' => '../../etc/passwd'])
            ->assertStatus(422);
    }

    public function test_the_ticket_holds_nothing_secret_and_no_session_id(): void
    {
        $ticket = $this->ticketFor($this->editor, $this->piece)['ticket'];
        [$payload] = explode('.', $ticket);
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);

        $this->assertSame(['p', 'u', 'k', 'o', 'id', 'x', 's'], array_keys($claims));
        $this->assertStringNotContainsString((string) $this->editor->password, $ticket);
        $this->assertStringNotContainsString($this->app['session']->getId(), $ticket);
    }
}
