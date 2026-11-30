<?php

namespace Callcocam\Rastro\Http;

use Callcocam\Rastro\Logs\LogReader;
use Callcocam\Rastro\Logs\LogSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * This site's Laravel log, read on demand for the support agent and only
 * for the central: each request is signed (X-Rastro-Timestamp and
 * X-Rastro-Signature, at most 60 s old). Masked entries, newest first;
 * nothing is stored anywhere.
 *
 * Query: `user_id` (only that user's entries), `around` (ISO time: ± 30 min).
 */
class LogsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $pathAndQuery = $request->getBaseUrl().$request->getPathInfo();
        $query = (string) $request->server('QUERY_STRING', '');

        if ($query !== '') {
            $pathAndQuery .= '?'.$query;
        }

        if (! LogSignature::valid(
            (string) config('rastro.key'),
            (string) $request->header('X-Rastro-Timestamp'),
            (string) $request->header('X-Rastro-Signature'),
            $pathAndQuery,
        )) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $until = null;
        $since = now()->subHours(max(1, (int) config('rastro.logs.hours', 24)));

        if (is_string($around = $request->query('around')) && $around !== '') {
            try {
                $moment = Carbon::parse($around);
                $since = $since->max($moment->copy()->subMinutes(30));
                $until = $moment->copy()->addMinutes(30);
            } catch (Throwable) {
                return response()->json(['message' => 'Invalid around.'], 422);
            }
        }

        $userId = $request->query('user_id');

        $entries = LogReader::fromConfig()->read(
            since: $since,
            until: $until,
            minLevel: (string) config('rastro.logs.min_level', 'warning'),
            userId: is_string($userId) && $userId !== '' ? mb_substr($userId, 0, 64) : null,
            max: min(200, max(1, (int) config('rastro.logs.max_entries', 50))),
        );

        return response()->json([
            'from' => $since->toIso8601String(),
            'to' => ($until ?? now())->toIso8601String(),
            'entries' => $entries,
        ]);
    }
}
