<?php

namespace Tests\Feature;

use App\Exceptions\MessagingException;
use App\Jobs\DispatchBroadcastRecipients;
use App\Models\BroadcastRecipient;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\BroadcastService;
use App\Support\AccountContext;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

class BroadcastUnlistedPhoneAudienceTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        $this->artisan('migrate')->assertSuccessful();

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Owner',
            'slug' => 'owner',
            'module_access' => '[]',
        ]);
        $this->owner = User::forceCreate([
            'name' => 'Broadcast test owner',
            'email' => 'broadcast-owner@example.test',
            'password' => 'fixture',
            'role_id' => $roleId,
        ]);
        $this->actingAs($this->owner);
        Queue::fake();
    }

    public function test_preview_includes_unlisted_numbers_without_persisting_contacts(): void
    {
        $preview = AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->preview([
            'type' => 'csv',
            'phones' => '15005550007',
        ]));

        $this->assertSame(1, $preview['count']);
        $this->assertSame(0, $preview['existing_contacts']);
        $this->assertSame(1, $preview['new_contacts']);
        $this->assertSame('+15005550007', $preview['sample'][0]['phone']);
        $this->assertDatabaseCount('contacts', 0);
    }

    public function test_immediate_send_saves_a_new_contact_only_after_opt_in_confirmation(): void
    {
        $template = $this->approvedTemplate();

        $broadcast = AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'Unlisted number campaign',
            'template_id' => $template->id,
            'audience' => [
                'type' => 'csv',
                'phones' => '15005550007',
                'opt_in_confirmed' => true,
            ],
            'personalization' => [],
        ], $this->owner->id, true));

        $this->assertSame('queued', $broadcast->status);
        $this->assertDatabaseHas('contacts', [
            'owner_id' => $this->owner->id,
            'phone_normalized' => '15005550007',
        ]);
        $this->assertDatabaseHas('broadcast_recipients', [
            'broadcast_id' => $broadcast->id,
            'status' => 'queued',
        ]);
        Queue::assertPushed(DispatchBroadcastRecipients::class);
    }

    public function test_scheduled_send_persists_recipient_mappings_and_reuses_them_at_dispatch(): void
    {
        $template = $this->approvedTemplate();
        $scheduledAt = now()->addHour();
        $broadcast = AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'Scheduled unlisted number campaign',
            'template_id' => $template->id,
            'scheduled_at' => $scheduledAt,
            'audience' => [
                'type' => 'csv',
                'phones' => '15005550008',
                'opt_in_confirmed' => true,
            ],
            'personalization' => [],
        ], $this->owner->id, true));

        $this->assertSame('scheduled', $broadcast->status);
        $this->assertDatabaseHas('contacts', [
            'owner_id' => $this->owner->id,
            'phone_normalized' => '15005550008',
        ]);
        $this->assertDatabaseCount('broadcast_recipients', 1);

        DB::table('broadcasts')->where('id', $broadcast->id)->update(['scheduled_at' => now()->subMinute()]);
        AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->dispatchScheduled());

        $this->assertDatabaseHas('contacts', [
            'owner_id' => $this->owner->id,
            'phone_normalized' => '15005550008',
        ]);
        $this->assertDatabaseHas('broadcasts', ['id' => $broadcast->id, 'status' => 'queued']);
        $this->assertDatabaseCount('broadcast_recipients', 1);
        Queue::assertPushed(DispatchBroadcastRecipients::class);
    }

    public function test_saving_a_draft_persists_mappings_without_dispatching_jobs_or_storing_phones_in_audience(): void
    {
        $template = $this->approvedTemplate();
        $broadcast = AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'Saved draft',
            'template_id' => $template->id,
            'audience' => [
                'type' => 'csv',
                'phones' => "15005550010\n15005550011",
            ],
            'personalization' => [],
        ], $this->owner->id));

        $this->assertSame('draft', $broadcast->status);
        $this->assertSame(2, $broadcast->total);
        $this->assertArrayNotHasKey('phones', $broadcast->audience);
        $this->assertDatabaseCount('contacts', 2);
        $this->assertDatabaseCount('broadcast_recipients', 2);
        Queue::assertNothingPushed();
    }

    public function test_legacy_phone_audience_backfill_is_idempotent_and_does_not_dispatch(): void
    {
        $template = $this->approvedTemplate();
        $broadcast = AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'Legacy draft',
            'template_id' => $template->id,
            'audience' => ['type' => 'all'],
            'personalization' => [],
        ], $this->owner->id));
        DB::table('broadcasts')->where('id', $broadcast->id)->update([
            'audience' => json_encode(['type' => 'csv', 'phones' => "15005550012\n15005550012"]),
        ]);

        $service = app(BroadcastService::class);
        $first = $service->backfillLegacyRecipients();
        $second = $service->backfillLegacyRecipients();

        $this->assertSame(1, $first['migrated']);
        $this->assertSame(0, $first['failed']);
        $this->assertSame(0, $second['scanned']);
        $this->assertDatabaseHas('contacts', [
            'owner_id' => $this->owner->id,
            'phone_normalized' => '15005550012',
        ]);
        $this->assertDatabaseCount('broadcast_recipients', 1);
        $this->assertArrayNotHasKey('phones', $broadcast->fresh()->audience);
        Queue::assertNothingPushed();
    }

    public function test_legacy_backfill_preserves_existing_recipient_status_and_error(): void
    {
        $template = $this->approvedTemplate();
        $broadcast = AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'Legacy campaign with delivery history',
            'template_id' => $template->id,
            'audience' => ['type' => 'all'],
            'personalization' => [],
        ], $this->owner->id));
        $contact = AccountContext::runFor($this->owner->id, fn () => Contact::create([
            'owner_id' => $this->owner->id,
            'phone' => '+15005550014',
            'phone_normalized' => '15005550014',
            'name' => 'Existing recipient',
        ]));
        $recipient = AccountContext::runFor($this->owner->id, fn () => BroadcastRecipient::create([
            'owner_id' => $this->owner->id,
            'broadcast_id' => $broadcast->id,
            'contact_id' => $contact->id,
            'status' => 'failed',
            'error' => 'Provider rejected the message',
        ]));
        DB::table('broadcasts')->where('id', $broadcast->id)->update([
            'audience' => json_encode(['type' => 'csv', 'phones' => '15005550014']),
        ]);

        $result = app(BroadcastService::class)->backfillLegacyRecipients();

        $this->assertSame(1, $result['migrated']);
        $this->assertDatabaseHas('broadcast_recipients', [
            'id' => $recipient->id,
            'status' => 'failed',
            'error' => 'Provider rejected the message',
        ]);
        Queue::assertNothingPushed();
    }

    #[DataProvider('bulkRecipientCounts')]
    public function test_bulk_recipient_drafts_are_persisted_in_batches_without_dispatching(int $count): void
    {
        $template = $this->approvedTemplate();
        $phones = [];
        for ($index = 0; $index < $count; $index++) {
            $phones[] = '1'.str_pad((string) $index, 10, '0', STR_PAD_LEFT);
        }

        $broadcast = AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'Bulk draft',
            'template_id' => $template->id,
            'audience' => ['type' => 'csv', 'phones' => implode("\n", $phones)],
            'personalization' => [],
        ], $this->owner->id));

        $this->assertSame($count, $broadcast->total);
        $this->assertDatabaseCount('contacts', $count);
        $this->assertDatabaseCount('broadcast_recipients', $count);
        $this->assertArrayNotHasKey('phones', $broadcast->audience);
        Queue::assertNothingPushed();
    }

    public static function bulkRecipientCounts(): array
    {
        return [
            'ten recipients' => [10],
            'one thousand recipients' => [1000],
            'ten thousand recipients' => [10000],
            'fifty thousand recipients' => [50000],
            'one hundred thousand recipients' => [100000],
        ];
    }

    public function test_identical_phone_numbers_are_isolated_between_workspaces(): void
    {
        $secondOwner = User::forceCreate([
            'name' => 'Second broadcast owner',
            'email' => 'broadcast-owner-two@example.test',
            'password' => 'fixture',
            'role_id' => $this->owner->role_id,
        ]);
        $firstTemplate = $this->approvedTemplate();
        $secondTemplate = AccountContext::runFor($secondOwner->id, fn () => MessageTemplate::create([
            'name' => 'second_workspace_notice',
            'category' => 'UTILITY',
            'language' => 'en_US',
            'body_text' => 'A test notice',
            'status' => 'APPROVED',
        ]));
        $phone = '15005550013';

        AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'First workspace',
            'template_id' => $firstTemplate->id,
            'audience' => ['type' => 'csv', 'phones' => $phone],
            'personalization' => [],
        ], $this->owner->id));
        AccountContext::runFor($secondOwner->id, fn () => app(BroadcastService::class)->create([
            'name' => 'Second workspace',
            'template_id' => $secondTemplate->id,
            'audience' => ['type' => 'csv', 'phones' => $phone],
            'personalization' => [],
        ], $secondOwner->id));

        $this->assertDatabaseCount('contacts', 2);
        $this->assertDatabaseHas('contacts', ['owner_id' => $this->owner->id, 'phone_normalized' => $phone]);
        $this->assertDatabaseHas('contacts', ['owner_id' => $secondOwner->id, 'phone_normalized' => $phone]);
        $this->assertDatabaseCount('broadcast_recipients', 2);
        Queue::assertNothingPushed();
    }

    public function test_sending_to_unlisted_numbers_requires_opt_in_confirmation(): void
    {
        $template = $this->approvedTemplate();

        try {
            AccountContext::runFor($this->owner->id, fn () => app(BroadcastService::class)->create([
                'name' => 'Unconfirmed campaign',
                'template_id' => $template->id,
                'audience' => [
                    'type' => 'csv',
                    'phones' => '15005550009',
                ],
                'personalization' => [],
            ], $this->owner->id, true));
        } catch (MessagingException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertStringContainsString('opted in', $exception->getMessage());
            $this->assertDatabaseCount('contacts', 0);
            $this->assertDatabaseCount('broadcasts', 0);

            return;
        }

        $this->fail('Sending to a new phone number must require opt-in confirmation.');
    }

    private function approvedTemplate(): MessageTemplate
    {
        return AccountContext::runFor($this->owner->id, fn () => MessageTemplate::create([
            'name' => 'approved_notice',
            'category' => 'UTILITY',
            'language' => 'en_US',
            'body_text' => 'A test notice',
            'status' => 'APPROVED',
        ]));
    }
}
