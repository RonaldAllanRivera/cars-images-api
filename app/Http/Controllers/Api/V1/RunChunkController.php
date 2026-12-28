<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ImportCancelledException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RunChunkRequest;
use App\Models\CsvImport;
use App\Models\WikimediaBlockEvent;
use App\Services\Imports\ImportLifecycle;
use App\Services\Runner\RunnerHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class RunChunkController extends Controller
{
    /**
     * Put an import in line for the background runner. Runs nothing itself.
     *
     * The route and the `outcomes` and `ran_seconds` fields date from when
     * the app drove runs chunk by chunk. They stay so that an installed older
     * version still gets a response it can read.
     */
    public function __invoke(
        RunChunkRequest $request,
        ImportLifecycle $lifecycle,
        RunnerHealth $health,
    ): JsonResponse {
        // Resolved and authorized as an object, not a class: the client names
        // which import to run, so that object has to reach the policy. The
        // check is permissive today - there is no ownership model in this app -
        // but a class-level gate could never become one.
        $import = CsvImport::findOrFail((int) $request->validated()['csv_import_id']);

        Gate::authorize('run', $import);

        try {
            $lifecycle->enqueue($import, $request->user());
        } catch (ImportCancelledException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'outcomes' => [],
            'ran_seconds' => 0,
            'remaining' => $import->searches()->where('status', 'pending')->count(),
            'blocked' => $this->currentBlock($health),
            'import_status' => $import->status->value,
        ]);
    }

    /**
     * @return array{status: int, retry_after_seconds: int}|null
     */
    private function currentBlock(RunnerHealth $health): ?array
    {
        if (! $health->isBlocked()) {
            return null;
        }

        return [
            'status' => WikimediaBlockEvent::latest('occurred_at')->latest('id')->value('status_code') ?? 429,
            'retry_after_seconds' => (int) ceil(now()->diffInSeconds($health->blockedUntil())),
        ];
    }
}
