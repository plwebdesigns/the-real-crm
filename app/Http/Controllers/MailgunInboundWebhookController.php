<?php

namespace App\Http\Controllers;

use App\Support\MailgunWebhookSignature;
use App\Support\RecordInboundLeadEmail;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class MailgunInboundWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        MailgunWebhookSignature $signature,
        RecordInboundLeadEmail $recorder,
    ): Response {
        $timestamp = $request->string('timestamp')->toString();
        $token = $request->string('token')->toString();
        $provided = $request->string('signature')->toString();

        if (! $signature->matches($timestamp, $token, $provided)) {
            abort(406);
        }

        $messageId = $recorder->messageIdFrom($request);

        if ($messageId === null) {
            abort(406);
        }

        if ($recorder->alreadyStored($messageId)) {
            return response('ok');
        }

        if (! $signature->timestampIsFresh($timestamp) || ! $signature->consume($token)) {
            abort(406);
        }

        try {
            $recorder->store($request, $messageId);
        } catch (Throwable $exception) {
            $signature->release($token);

            throw $exception;
        }

        return response('ok');
    }
}
