<?php

// Ye file API key-protected integration endpoints ke liye hai.

use App\Http\Controllers\Api\PublicApiController;
use App\Http\Controllers\Api\WebhookEndpointController;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\StartStatefulApiSession;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->withoutMiddleware(StartStatefulApiSession::class)->group(function () {
    Route::controller(PublicApiController::class)->group(function () {
        Route::get('/me', 'me')->name('public-api.me')->middleware(AuthenticateApiKey::class);
        Route::get('/contacts', 'contacts')->middleware(AuthenticateApiKey::class.':contacts:read');
        Route::post('/contacts', 'storeContact')->middleware(AuthenticateApiKey::class.':contacts:write');
        Route::get('/contacts/{contact}', 'showContact')->middleware(AuthenticateApiKey::class.':contacts:read');
        Route::patch('/contacts/{contact}', 'updateContact')->middleware(AuthenticateApiKey::class.':contacts:write');
        Route::get('/conversations', 'conversations')->middleware(AuthenticateApiKey::class.':conversations:read');
        Route::get('/conversations/{conversation}', 'showConversation')->middleware(AuthenticateApiKey::class.':conversations:read');
        Route::get('/conversations/{conversation}/messages', 'messages')->middleware(AuthenticateApiKey::class.':messages:read');
        Route::post('/messages', 'sendMessage')->middleware(AuthenticateApiKey::class.':messages:send');
        Route::get('/enquiry-types', 'enquiryTypes')->middleware(AuthenticateApiKey::class.':enquiries:send');
        Route::get('/template-mappings', 'templateMappings')->middleware(AuthenticateApiKey::class.':template-mappings:read');
        Route::get('/templates', 'templates')->middleware(AuthenticateApiKey::class.':templates:read');
        Route::get('/message-status', 'messageStatus')->middleware(AuthenticateApiKey::class.':messages:read');
        Route::get('/enquiries/{enquiryId}', 'enquiryStatus')->where('enquiryId', '[A-Za-z0-9._-]{1,100}')
            ->middleware(AuthenticateApiKey::class.':enquiries:send');
        Route::post('/enquiries', 'storeEnquiry')->middleware(AuthenticateApiKey::class.':enquiries:send');
        Route::post('/broadcasts', 'storeBroadcast')->middleware(AuthenticateApiKey::class.':broadcasts:send');
        Route::get('/broadcasts/{broadcast}', 'showBroadcast')->middleware(AuthenticateApiKey::class.':broadcasts:send');
    });

    Route::apiResource('webhooks', WebhookEndpointController::class)
        ->parameters(['webhooks' => 'webhookEndpoint'])
        ->middleware(AuthenticateApiKey::class.':webhooks:manage');
});
