<?php

namespace Tests\Feature;

use App\Exceptions\MetaApiException;
use App\Models\WhatsappConfig;
use App\Services\MetaCloudApiService;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class MetaApiErrorDetailsTest extends TestCase
{
    public function test_interactive_payloads_match_the_meta_cloud_api_shape(): void
    {
        $service = app(MetaCloudApiService::class);

        $buttons = $service->buttonsPayload('How can we help?', [
            ['id' => 'option_1', 'title' => 'Pricing'],
        ], 'Need help?', 'Reply to continue');

        $this->assertSame('button', $buttons['interactive']['type']);
        $this->assertSame(['type' => 'text', 'text' => 'Need help?'], $buttons['interactive']['header']);
        $this->assertSame([
            'type' => 'reply',
            'reply' => ['id' => 'option_1', 'title' => 'Pricing'],
        ], $buttons['interactive']['action']['buttons'][0]);

        $list = $service->listPayload('Choose a service', 'View options', [
            ['title' => '', 'rows' => [['id' => 'row_1', 'title' => 'Support']]],
        ]);

        $this->assertSame('list', $list['interactive']['type']);
        $this->assertSame('Options', $list['interactive']['action']['sections'][0]['title']);
        $this->assertSame('row_1', $list['interactive']['action']['sections'][0]['rows'][0]['id']);
        $this->assertArrayNotHasKey('header', $list['interactive']);
    }

    public function test_send_message_preserves_meta_error_data_details(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.whatsapp.host' => 'graph.facebook.com',
            'services.whatsapp.api_version' => 'v22.0',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            '*/*/123456/messages' => Http::response([
                'error' => [
                    'message' => '(#100) Invalid parameter',
                    'code' => 100,
                    'error_data' => ['details' => 'The button title is invalid.'],
                ],
            ], 400),
        ]);

        $config = new WhatsappConfig([
            'phone_number_id' => '123456',
            'access_token' => 'test-token',
        ]);

        try {
            app(MetaCloudApiService::class)->sendMessage($config, '15550000000', ['type' => 'interactive']);
            $this->fail('The failed Meta response was accepted.');
        } catch (MetaApiException $error) {
            $this->assertSame(100, $error->providerCode);
            $this->assertSame('The button title is invalid.', $error->providerDetails);
        }
    }

    public function test_account_information_fetches_supported_meta_fields_without_fabricating_usage(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.whatsapp.host' => 'graph.facebook.com',
            'services.whatsapp.api_version' => 'v27.0',
            'services.whatsapp.app_id' => 'test-app-id',
            'services.whatsapp.app_secret' => 'test-app-secret',
            'services.whatsapp.business_id' => 'business-1',
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $fields = $query['fields'] ?? '';

            if ($path === '/v27.0/123456') {
                if ($fields === 'whatsapp_business_manager_messaging_limit') {
                    return Http::response(['whatsapp_business_manager_messaging_limit' => 'TIER_2K']);
                }
                if ($fields === 'id,display_phone_number,verified_name,quality_rating,status,name_status,code_verification_status') {
                    return Http::response(['error' => ['message' => 'Unsupported optional field.', 'code' => 100]], 400);
                }
                if ($fields === 'id,display_phone_number,verified_name,quality_rating,status') {
                    return Http::response([
                        'id' => '123456',
                        'display_phone_number' => '+1 555 0100',
                        'verified_name' => 'Example Business',
                        'quality_rating' => 'GREEN',
                        'status' => 'CONNECTED',
                    ]);
                }
                if ($fields === 'name_status') {
                    return Http::response(['name_status' => 'APPROVED']);
                }
                if ($fields === 'code_verification_status') {
                    return Http::response(['error' => ['message' => 'Unsupported field.', 'code' => 100]], 400);
                }
                if ($fields === 'account_mode') {
                    return Http::response(['account_mode' => 'LIVE']);
                }
                if ($fields === 'throughput') {
                    return Http::response(['throughput' => ['level' => 'STANDARD']]);
                }
                if ($fields === 'is_official_business_account') {
                    return Http::response(['is_official_business_account' => false]);
                }

                return Http::response(['error' => ['message' => 'Unsupported field.', 'code' => 100]], 400);
            }

            if ($path === '/v27.0/123456/whatsapp_business_profile') {
                return Http::response(['data' => [[
                    'description' => 'Business profile description',
                    'email' => 'hello@example.test',
                    'profile_picture_url' => 'https://example.test/profile.jpg',
                    'websites' => ['https://example.test'],
                    'vertical' => 'RETAIL',
                ]]]);
            }

            if ($path === '/v27.0/business-1/owned_whatsapp_business_accounts') {
                return Http::response(['data' => [['id' => 'waba-1', 'name' => 'Example WABA']]]);
            }

            if ($path === '/v27.0/waba-1' && $fields === 'status') {
                return Http::response(['id' => 'waba-1', 'status' => 'ACTIVE']);
            }

            if ($path === '/v27.0/waba-1') {
                return Http::response([
                    'id' => 'waba-1',
                    'name' => 'Example WABA',
                    'account_review_status' => 'APPROVED',
                    'business_verification_status' => 'VERIFIED',
                ]);
            }

            if ($path === '/v27.0/waba-1/phone_numbers') {
                return Http::response(['data' => [['id' => '123456', 'display_phone_number' => '+1 555 0100']]]);
            }

            if ($path === '/v27.0/business-1') {
                return Http::response(['id' => 'business-1', 'name' => 'Example Business', 'verification_status' => 'verified']);
            }

            if ($path === '/v27.0/debug_token') {
                return Http::response(['data' => [
                    'is_valid' => true,
                    'app_id' => 'issuing-app-id',
                    'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],
                ]]);
            }

            return Http::response(['error' => ['message' => 'Unexpected test request.', 'code' => 100]], 400);
        });

        $config = new WhatsappConfig([
            'phone_number_id' => '123456',
            'waba_id' => 'waba-1',
            'access_token' => 'test-access-token',
        ]);

        $information = app(MetaCloudApiService::class)->fetchAccountInformation($config);

        $this->assertSame('Example Business', $information['phone']['verified_name']);
        $this->assertSame('CONNECTED', $information['phone']['status']);
        $this->assertSame('APPROVED', $information['phone']['name_status']);
        $this->assertSame('LIVE', $information['phone']['account_mode']);
        $this->assertSame('TIER_2K', $information['messaging_limit']['tier']);
        $this->assertSame(2000, $information['messaging_limit']['value']);
        $this->assertNull($information['messaging_limit']['used']);
        $this->assertNull($information['messaging_limit']['remaining']);
        $this->assertNull($information['messaging_limit']['usage_percent']);
        $this->assertSame('VERIFIED', $information['waba']['business_verification_status']);
        $this->assertTrue($information['permissions']['metadata_access']);
        $this->assertTrue($information['permissions']['messaging_access']);
        $this->assertFalse($information['permissions']['portfolio_access']);
        $this->assertFalse($information['permissions']['app_id_matches']);
        $this->assertSame('issuing-app-id', $information['permissions']['token_app_id']);
        $this->assertStringContainsString('does not match', $information['errors']['app_id_mismatch']['message']);
        $this->assertArrayHasKey('phone_code_verification_status', $information['errors']);
        $this->assertStringNotContainsString('test-access-token', json_encode($information));
        $this->assertStringNotContainsString('test-app-secret', json_encode($information));
    }

    public function test_account_information_explains_meta_app_and_access_token_mismatch(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.whatsapp.host' => 'graph.facebook.com',
            'services.whatsapp.api_version' => 'v27.0',
            'services.whatsapp.app_id' => 'configured-app-id',
            'services.whatsapp.app_secret' => 'configured-app-secret',
            'services.whatsapp.business_id' => 'business-1',
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $fields = $query['fields'] ?? '';

            if ($path === '/v27.0/123456' && str_contains($fields, 'display_phone_number')) {
                return Http::response([
                    'id' => '123456',
                    'display_phone_number' => '+1 555 0100',
                    'verified_name' => 'Example Business',
                    'quality_rating' => 'GREEN',
                    'status' => 'CONNECTED',
                ]);
            }
            if ($path === '/v27.0/123456' && $fields === 'whatsapp_business_manager_messaging_limit') {
                return Http::response(['whatsapp_business_manager_messaging_limit' => 'TIER_50']);
            }
            if ($path === '/v27.0/123456') {
                return Http::response(['error' => ['message' => 'Unsupported optional field.', 'code' => 100]], 400);
            }
            if ($path === '/v27.0/123456/whatsapp_business_profile') {
                return Http::response(['data' => [[]]]);
            }
            if ($path === '/v27.0/business-1/owned_whatsapp_business_accounts') {
                return Http::response(['data' => [['id' => 'waba-1', 'name' => 'Example WABA']]]);
            }
            if ($path === '/v27.0/waba-1/phone_numbers') {
                return Http::response(['data' => [['id' => '123456', 'display_phone_number' => '+1 555 0100']]]);
            }
            if ($path === '/v27.0/waba-1' && $fields === 'status') {
                return Http::response(['id' => 'waba-1', 'status' => 'ACTIVE']);
            }
            if ($path === '/v27.0/waba-1') {
                return Http::response(['id' => 'waba-1', 'name' => 'Example WABA']);
            }
            if ($path === '/v27.0/business-1') {
                return Http::response(['id' => 'business-1', 'name' => 'Example Business']);
            }
            if ($path === '/v27.0/debug_token') {
                return Http::response([
                    'error' => [
                        'message' => 'The App_id in the input_token did not match the Viewing App',
                        'code' => 100,
                        'fbtrace_id' => 'test-app-mismatch-trace',
                    ],
                ], 400);
            }

            return Http::response(['error' => ['message' => 'Unexpected test request.', 'code' => 100]], 400);
        });

        $config = new WhatsappConfig([
            'phone_number_id' => '123456',
            'waba_id' => 'waba-1',
            'access_token' => 'private-test-token',
        ]);
        $information = app(MetaCloudApiService::class)->fetchAccountInformation($config);

        $this->assertFalse($information['permissions']['available']);
        $this->assertFalse($information['permissions']['app_id_matches']);
        $this->assertStringContainsString('different app', $information['errors']['app_id_mismatch']['message']);
        $this->assertSame('test-app-mismatch-trace', $information['errors']['app_id_mismatch']['trace_id']);
        $this->assertStringNotContainsString('private-test-token', json_encode($information));
    }

    public function test_account_information_reports_an_invalid_token_without_falling_back_to_local_status(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.whatsapp.host' => 'graph.facebook.com',
            'services.whatsapp.api_version' => 'v27.0',
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/v27.0/123456') {
                return Http::response([
                    'error' => [
                        'message' => 'Invalid OAuth access token',
                        'code' => 190,
                        'fbtrace_id' => 'test-trace',
                    ],
                ], 401);
            }

            return Http::response(['error' => ['message' => 'Unexpected test request.']], 400);
        });

        $config = new WhatsappConfig([
            'phone_number_id' => '123456',
            'access_token' => 'expired-test-token',
            'status' => 'connected',
        ]);

        try {
            app(MetaCloudApiService::class)->fetchAccountInformation($config);
            $this->fail('Invalid Meta credentials were treated as a successful account connection.');
        } catch (MetaApiException $error) {
            $this->assertSame(401, $error->httpStatus);
            $this->assertSame(190, $error->providerCode);
        }

        Http::assertSentCount(1);
    }
}
