<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StickyPageClusterTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_and_staff_dashboards_pin_the_header_tools(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($owner)
            ->get(route('owner.dashboard'))
            ->assertOk()
            ->assertSee('class="sticky-page-cluster"', false)
            ->assertSee('Dashboard', false);

        $this->actingAs($staff)
            ->get(route('staff.dashboard'))
            ->assertOk()
            ->assertSee('class="sticky-page-cluster"', false)
            ->assertSee('Staff Dashboard', false);
    }

    public function test_owner_dispatch_pins_the_summary_cards(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        $this->actingAs($owner)
            ->get(route('owner.dispatch'))
            ->assertOk()
            ->assertSee('class="sticky-page-cluster sticky-page-cluster--cards"', false)
            ->assertSee('dsp-stat-total', false)
            ->assertSee('dsp-stat-pending', false);
    }
}
