<?php

namespace Tests\Feature;

use App\Exceptions\WikimediaBlockedException;
use App\Services\Images\WikimediaClient;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class WikimediaBlockHandlingTest extends TestCase
{
    public function test_throws_wikimedia_blocked_exception_on_429(): void
    {
        Http::fake([
            '*' => Http::response('Rate limit exceeded', 429, ['Retry-After' => '60']),
        ]);

        /** @var WikimediaClient $client */
        $client = app(WikimediaClient::class);

        try {
            $client->filesInCategory('Toyota RAV4');
            $this->fail('Expected WikimediaBlockedException');
        } catch (WikimediaBlockedException $e) {
            $this->assertSame(429, $e->statusCode);
            $this->assertSame(60, $e->retryAfterSeconds);
            $this->assertStringContainsString('Rate limit', $e->responseExcerpt);
        }
    }

    public function test_throws_wikimedia_blocked_exception_on_403(): void
    {
        Http::fake([
            '*' => Http::response('Forbidden', 403),
        ]);

        /** @var WikimediaClient $client */
        $client = app(WikimediaClient::class);

        $this->expectException(WikimediaBlockedException::class);

        $client->filesInCategory('Toyota RAV4');
    }

    /**
     * A busy MediaWiki says so in the body of an HTTP 200. Read as an answer,
     * it would mean "this category is empty" and be cached.
     */
    #[TestWith(['maxlag'])]
    #[TestWith(['ratelimited'])]
    public function test_a_busy_reply_with_status_200_is_a_block_and_is_not_cached(string $code): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['code' => $code, 'info' => 'Waiting for 10.0.0.1: 6 seconds lagged.']], 200, ['Retry-After' => '5'])
            ->push(['query' => ['pages' => []]]),
        ]);
        $client = app(WikimediaClient::class);

        try {
            $client->filesInCategory('Toyota RAV4');
            $this->fail('Expected WikimediaBlockedException');
        } catch (WikimediaBlockedException $e) {
            $this->assertSame(5, $e->retryAfterSeconds);
            $this->assertStringContainsString($code, $e->responseExcerpt);
        }

        $client->filesInCategory('Toyota RAV4');
        Http::assertSentCount(2);
    }

    public function test_any_other_api_error_is_a_failure_not_an_empty_answer(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 'internal_api_error', 'info' => 'Something broke.']])]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('internal_api_error: Something broke.');

        app(WikimediaClient::class)->resolveCategory('Toyota RAV4');
    }

    /**
     * Cast to an integer, either would mean "ask again right now".
     */
    #[TestWith(['Mon, 28 Dec 2026 12:00:00 GMT'])]
    #[TestWith(['0'])]
    public function test_a_retry_after_without_a_number_of_seconds_counts_as_missing(string $header): void
    {
        Http::fake(['*' => Http::response('Rate limit exceeded', 429, ['Retry-After' => $header])]);

        try {
            app(WikimediaClient::class)->filesInCategory('Toyota RAV4');
            $this->fail('Expected WikimediaBlockedException');
        } catch (WikimediaBlockedException $e) {
            $this->assertNull($e->retryAfterSeconds);
        }
    }

    public function test_user_agent_includes_contact_info(): void
    {
        Http::fake([
            '*' => Http::response(['query' => ['search' => []]], 200),
        ]);

        /** @var WikimediaClient $client */
        $client = app(WikimediaClient::class);

        $client->filesInCategory('Toyota RAV4');

        Http::assertSent(function ($request) {
            $ua = $request->header('User-Agent')[0] ?? '';

            return str_contains($ua, 'CarsImagesApi/1.0')
                && (str_contains($ua, 'http') || str_contains($ua, '@'));
        });
    }

    public function test_request_includes_maxlag_parameter(): void
    {
        Http::fake([
            '*' => Http::response(['query' => ['search' => []]], 200),
        ]);

        /** @var WikimediaClient $client */
        $client = app(WikimediaClient::class);

        $client->filesInCategory('Toyota RAV4');

        Http::assertSent(function ($request) {
            return ($request->data()['maxlag'] ?? null) == 5
                || str_contains($request->url(), 'maxlag=5');
        });
    }
}
