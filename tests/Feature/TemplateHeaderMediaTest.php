<?php

namespace Tests\Feature;

use App\Exceptions\MessagingException;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\WhatsappConfig;
use App\Services\TemplateHeaderMediaService;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

class TemplateHeaderMediaTest extends TestCase
{
    private const PDF = "%PDF-1.4\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        \App\Support\AccountContext::setOwnerId(1);

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);

        $this->artisan('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/0001_01_01_000017_create_message_templates_table.php',
            'database/migrations/2026_11_30_000100_add_header_preview_path_to_message_templates.php',
            'database/migrations/2026_11_30_000200_add_reusable_header_media_to_message_templates.php',
        ]])->assertSuccessful();

        foreach (['users', 'message_templates'] as $table) {
            Schema::table($table, fn ($blueprint) => $blueprint->unsignedBigInteger('owner_id')->nullable());
        }

        Http::preventStrayRequests();
    }

    public function test_the_existing_routes_upload_preview_replace_and_remove_a_reusable_document(): void
    {
        $user = new User;
        $user->forceFill(['id' => 1, 'role' => 'owner'])->syncOriginal();
        $this->actingAs($user, 'sanctum');

        $template = $this->documentTemplate();
        $url = '/api/app/whatsapp/templates/'.$template->id;

        $this->post($url.'/header-media', ['file' => UploadedFile::fake()->createWithContent('guide.pdf', self::PDF)])
            ->assertOk()
            ->assertJsonPath('header_media_stored', true)
            ->assertJsonPath('header_media_filename', 'guide.pdf');
        $firstVersion = $template->refresh()->header_media_version;

        $preview = $this->get($url.'/preview?stored=1')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(self::PDF, $this->previewContent($preview));

        $partial = $this->get($url.'/preview?stored=1', ['Range' => 'bytes=0-3'])
            ->assertStatus(206)
            ->assertHeader('content-range', 'bytes 0-3/'.strlen(self::PDF));
        $this->assertSame('%PDF', $this->previewContent($partial));

        $this->withHeader('Accept', 'application/json')
            ->post($url.'/header-media', ['file' => UploadedFile::fake()->image('wrong-type.png')])
            ->assertUnprocessable();
        $this->assertSame($firstVersion, $template->refresh()->header_media_version);

        $this->post($url.'/header-media', ['file' => UploadedFile::fake()->createWithContent('new.pdf', self::PDF.'revision')])
            ->assertOk()
            ->assertJsonPath('header_media_filename', 'new.pdf');
        $this->assertNotSame($firstVersion, $template->refresh()->header_media_version);
        $this->assertSame(self::PDF.'revision', $this->previewContent($this->get($url.'/preview?stored=1')->assertOk()));

        $this->postJson($url.'/header-media', ['remove' => false])->assertUnprocessable();
        $this->postJson($url.'/header-media', ['remove' => true])->assertOk()
            ->assertJsonPath('header_media_stored', false)
            ->assertJsonPath('header_media_preview_url', null);
        $this->assertDatabaseCount('template_header_media_chunks', 0);
        $this->get($url.'/preview?stored=1')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_stored_media_resolution_ignores_existing_public_urls_and_approval_handles(): void
    {
        $template = $this->documentTemplate();
        $template->forceFill(['header_media_url' => 'https://example.com/guide.pdf', 'header_handle' => '123456'])->save();

        try {
            app(TemplateHeaderMediaService::class)->resolveStored($template, new WhatsappConfig);
            $this->fail('Media outside the CRM was accepted.');
        } catch (MessagingException $error) {
            $this->assertSame('template_media_unavailable', $error->errorCode);
        }
        Http::assertNothingSent();
    }

    public function test_a_temporary_meta_upload_failure_keeps_the_stored_file_and_can_be_retried(): void
    {
        $service = app(TemplateHeaderMediaService::class);
        $template = $service->save($this->documentTemplate(), UploadedFile::fake()->createWithContent('guide.pdf', self::PDF), null);
        $config = new WhatsappConfig(['phone_number_id' => '123456', 'access_token' => 'test-token']);
        Http::fake(['*/123456/media' => Http::sequence()
            ->push(['error' => ['message' => 'Provider detail']], 503)
            ->push(['id' => '987654'])]);

        try {
            $service->resolveStored($template, $config);
            $this->fail('The upload unexpectedly succeeded.');
        } catch (MessagingException $error) {
            $this->assertSame('temporary_unavailable', $error->errorCode);
            $this->assertSame(502, $error->status);
            $this->assertStringNotContainsString('Provider detail', $error->getMessage());
        }

        $this->assertSame('987654', $service->resolveStored($template->refresh(), $config)['id']);
        Http::assertSentCount(2);
    }

    public function test_a_stored_media_id_is_reused_and_reuploaded_when_it_expires_or_is_rejected(): void
    {
        $service = app(TemplateHeaderMediaService::class);
        $template = $service->save($this->documentTemplate(), UploadedFile::fake()->createWithContent('guide.pdf', self::PDF), null);
        $config = new WhatsappConfig(['phone_number_id' => '123456', 'access_token' => 'test-token']);
        $uploads = 0;
        Http::fake([
            '*/123456/media' => function (Request $request) use (&$uploads) {
                $this->assertSame(0, DB::transactionLevel());
                $this->assertTrue($request->hasFile('file', null, 'guide.pdf'));
                $this->assertStringContainsString(self::PDF, $request->body());

                return Http::response(['id' => (string) ++$uploads]);
            },
            '*/1?phone_number_id=123456' => Http::response(['error' => ['code' => 100]], 404),
        ]);

        $this->assertSame(['id' => '1', 'filename' => 'guide.pdf'], $service->resolveStored($template, $config));
        $this->assertSame('1', $service->resolveStored($template, $config)['id']);
        $this->travel(6)->minutes();
        $this->assertSame('2', $service->resolveStored($template, $config)['id']);
        $this->assertSame('3', $service->refreshStored($template, $config, '2')['id']);
        $this->assertSame('3', $service->refreshStored($template, $config, '2')['id']);
        $this->travel(29)->days();
        $this->assertSame('4', $service->resolveStored($template, $config)['id']);
        Http::assertSentCount(5);
    }

    public function test_invalid_stored_file_contents_are_rejected_before_meta_upload(): void
    {
        $service = app(TemplateHeaderMediaService::class);
        $template = $service->save($this->documentTemplate(), UploadedFile::fake()->createWithContent('guide.pdf', self::PDF), null);
        $config = new WhatsappConfig(['phone_number_id' => '123456']);
        DB::table('template_header_media_chunks')->update(['contents' => base64_encode('wrong content')]);

        try {
            $service->resolveStored($template, $config);
            $this->fail('Corrupt stored media was accepted.');
        } catch (MessagingException $error) {
            $this->assertSame('template_media_unavailable', $error->errorCode);
            $this->assertSame(422, $error->status);
        }
        Http::assertNothingSent();
    }

    private function documentTemplate(): MessageTemplate
    {
        return MessageTemplate::create(['owner_id' => 1, 'name' => 'guide', 'header_type' => 'DOCUMENT', 'status' => 'APPROVED']);
    }

    private function previewContent(TestResponse $response): string
    {
        $path = $response->baseResponse->getFile()->getPathname();
        ob_start();
        try {
            $response->baseResponse->sendContent();
            $this->assertFileDoesNotExist($path);

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
