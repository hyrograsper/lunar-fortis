<?php

namespace Hyrograsper\LunarFortis\Http\Controllers;

use Exception;
use Hyrograsper\LunarFortis\Data\TransactionPostback;
use Hyrograsper\LunarFortis\Events\TransactionPostbackReceived;
use Hyrograsper\LunarFortis\Services\FortisHttpService;
use Hyrograsper\LunarFortis\Support\PostbackCredentials;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Receives Fortis transaction postbacks. A delivery is only a nudge: the
 * transaction is re-read from the API before anything is dispatched. Any non-2xx
 * reply makes Fortis try again later, up to the config's number_of_attempts.
 */
class TransactionPostbackController
{
    public function __invoke(Request $request, FortisHttpService $fortis): Response
    {
        if (! $this->authorized($request)) {
            return response('Unauthorized', 401, ['WWW-Authenticate' => 'Basic realm="lunar-fortis"']);
        }

        $postback = TransactionPostback::fromPayload($request->all());

        if ($postback === null) {
            Log::warning('LunarFortis: Ignored a postback that was not a readable transaction', [
                'resource' => $request->input('resource'),
                'type' => $request->input('type'),
            ]);

            return response('Unprocessable postback', 422);
        }

        try {
            $transaction = $fortis->getTransaction($postback->transactionId)['data'] ?? null;
        } catch (Exception $exception) {
            Log::warning('LunarFortis: Could not re-read the transaction from a postback; Fortis will retry', [
                'transaction_id' => $postback->transactionId,
                'error' => $exception->getMessage(),
            ]);

            return response('Transaction could not be verified', 503);
        }

        if (! $this->matchesPostback($transaction, $postback)) {
            Log::warning('LunarFortis: The re-read transaction did not match the postback', [
                'transaction_id' => $postback->transactionId,
            ]);

            return response('Transaction could not be verified', 503);
        }

        TransactionPostbackReceived::dispatch($postback, $transaction);

        return response('', 200);
    }

    private function matchesPostback(mixed $transaction, TransactionPostback $postback): bool
    {
        if (! is_array($transaction)) {
            return false;
        }

        return ($transaction['id'] ?? null) === $postback->transactionId;
    }

    private function authorized(Request $request): bool
    {
        if (! PostbackCredentials::present()) {
            return false;
        }

        if (! hash_equals((string) PostbackCredentials::username(), (string) $request->getUser())) {
            return false;
        }

        return hash_equals((string) PostbackCredentials::password(), (string) $request->getPassword());
    }
}
