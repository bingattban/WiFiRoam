<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_health_endpoint_reports_live_mariadb_and_defaults(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJsonPath('data.service', 'wifi-roam')
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.database', 'ok')
            ->assertJsonPath('data.default_currency', 'YER')
            ->assertJsonPath('data.accounting_timezone', 'Asia/Aden');
    }
}
