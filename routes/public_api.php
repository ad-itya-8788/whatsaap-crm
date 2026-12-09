<?php

// Ye file API key-protected integration endpoints ke liye hai.

use App\Http\Controllers\Api\PublicApiController;
use App\Http\Controllers\Api\WebhookEndpointController;
use App\Http\Middleware\AuthenticateApiKey;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->controller(PublicApiController::class)->group(function () {
    try {
        Route::get('/me', 'me')->middleware(AuthenticateApiKey::class);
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
        Route::post('/enquiries', 'storeEnquiry')->middleware(AuthenticateApiKey::class.':enquiries:send');
        Route::post('/broadcasts', 'storeBroadcast')->middleware(AuthenticateApiKey::class.':broadcasts:send');
        Route::get('/broadcasts/{broadcast}', 'showBroadcast')->middleware(AuthenticateApiKey::class.':broadcasts:send');
    } catch (\Throwable $unexpectedError) {
        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});

Route::prefix('v1')->middleware(AuthenticateApiKey::class.':webhooks:manage')->group(function () {
    try {
        Route::apiResource('webhooks', WebhookEndpointController::class)->parameters(['webhooks' => 'webhookEndpoint']);
    } catch (\Throwable $unexpectedError) {
        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
        throw $unexpectedError;
    }
});
