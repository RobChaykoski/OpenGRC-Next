<?php

namespace App\Listeners;

use App\Services\Connectivity\ApiConversationRecorder;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;

class RecordApiConversationEvent
{
    public function __construct(private readonly ApiConversationRecorder $recorder) {}

    public function requestSent(RequestSending $event): void
    {
        $this->recorder->requestSent($event->request);
    }

    public function responseReceived(ResponseReceived $event): void
    {
        $this->recorder->responseReceived($event->request, $event->response->status());
    }

    public function connectionFailed(ConnectionFailed $event): void
    {
        $this->recorder->connectionFailed($event->request, $event->exception);
    }
}
