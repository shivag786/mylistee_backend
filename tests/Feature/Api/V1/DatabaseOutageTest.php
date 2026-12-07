<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

/**
 * When live MySQL briefly refuses connections the API must say "try again"
 * (503), not "error" (500): the web panel used to treat the 500 from
 * auth/me as a dead session and log people out on refresh.
 */
class DatabaseOutageTest extends TestCase
{
    private function failWith(string $message): void
    {
        Route::get('/api/v1/__db-test', fn () => throw new QueryException(
            'mysql',
            'select * from `personal_access_tokens` where `id` = ? limit 1',
            [360],
            new PDOException($message),
        ));
    }

    public function test_a_refused_connection_is_a_503_to_retry(): void
    {
        $this->failWith('SQLSTATE[HY000] [2002] Connection refused');

        $this->getJson('/api/v1/__db-test')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertJson(['success' => false, 'message' => 'Listee is busy for a moment. Please try again in a few seconds.']);
    }

    public function test_the_other_outage_shapes_seen_on_live_are_503_too(): void
    {
        foreach ([
            'SQLSTATE[HY000] [2002] Operation not permitted',
            'SQLSTATE[HY000] [1040] Too many connections',
            "SQLSTATE[HY000] [1203] User already has more than 'max_user_connections' active connections",
            'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
        ] as $message) {
            $this->refreshApplication();
            $this->failWith($message);
            $this->getJson('/api/v1/__db-test')->assertStatus(503);
        }
    }

    public function test_a_real_query_bug_stays_a_500(): void
    {
        $this->failWith("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'nope' in 'where clause'");

        $this->getJson('/api/v1/__db-test')->assertStatus(500);
    }
}
