<?php

use App\Http\Controllers\Crm\OmnichannelChannelController;
use App\Http\Controllers\Crm\OmnichannelConversationController;
use Illuminate\Support\Facades\Route;

// Inbox omnichannel (T6C-CRM-PR3, #1454). Prefix kebab-case; parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:omnichannel_inbox,true')->group(function () {
    Route::get('omnichannel/conversations', [OmnichannelConversationController::class, 'index']);
    Route::get('omnichannel/conversations/{conversation}', [OmnichannelConversationController::class, 'show']);
    Route::patch('omnichannel/conversations/{conversation}', [OmnichannelConversationController::class, 'update'])
        ->middleware('permission:omnichannel_inbox.edit,true');
    Route::get('omnichannel/conversations/{conversation}/messages', [OmnichannelConversationController::class, 'messages']);
    Route::post('omnichannel/conversations/{conversation}/messages', [OmnichannelConversationController::class, 'storeMessage'])
        ->middleware('permission:omnichannel_inbox.create,true');

    Route::get('omnichannel/channels', [OmnichannelChannelController::class, 'index']);
    Route::get('omnichannel/channels/{channel}', [OmnichannelChannelController::class, 'show']);
    Route::post('omnichannel/channels', [OmnichannelChannelController::class, 'store'])
        ->middleware('permission:omnichannel_inbox.create,true');
    Route::put('omnichannel/channels/{channel}', [OmnichannelChannelController::class, 'update'])
        ->middleware('permission:omnichannel_inbox.edit,true');
    Route::delete('omnichannel/channels/{channel}', [OmnichannelChannelController::class, 'destroy'])
        ->middleware('permission:omnichannel_inbox.delete,true');
    Route::post('omnichannel/channels/{channel}/test-connection', [OmnichannelChannelController::class, 'testConnection'])
        ->middleware('permission:omnichannel_inbox.edit,true');
});
