<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-08 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_history_starts_with_every_recorded_sale(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->seedSales();

        $response = $this->actingAs($owner)->get(route('owner.sales.history'));

        $response->assertOk();
        $response->assertSee('Revenue History');
        $response->assertSee('All recorded sales');
        $response->assertSee('Today');
        $response->assertSee('This week');
        $response->assertSee('This month');
        $response->assertSee('All previous months');
        $response->assertSee('Custom range');
        $response->assertSee('North Store');
        $response->assertSee('South Store');
        $response->assertSee('West Store');
        $response->assertSee('East Store');
        $response->assertSee('₱750.00');
    }

    public function test_date_filters_limit_the_sales_list(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->seedSales();

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['range' => 'today']))
            ->assertOk()
            ->assertSee('North Store')
            ->assertDontSee('South Store')
            ->assertSee('₱100.00');

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['range' => 'week']))
            ->assertOk()
            ->assertSee('North Store')
            ->assertDontSee('South Store')
            ->assertSee('₱100.00');

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['range' => 'month']))
            ->assertOk()
            ->assertSee('North Store')
            ->assertSee('South Store')
            ->assertDontSee('West Store')
            ->assertSee('₱300.00');

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['range' => 'previous']))
            ->assertOk()
            ->assertSee('West Store')
            ->assertSee('East Store')
            ->assertDontSee('North Store')
            ->assertSee('₱450.00');

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['range' => '2026-09']))
            ->assertOk()
            ->assertSee('West Store')
            ->assertDontSee('East Store')
            ->assertSee('₱400.00');

        $this->actingAs($manager)
            ->get(route('manager.sales.history', [
                'range' => 'custom',
                'from' => '2026-10-01',
                'to' => '2026-10-02',
            ]))
            ->assertOk()
            ->assertSee('South Store')
            ->assertDontSee('North Store')
            ->assertSee('₱200.00');
    }

    public function test_status_filter_limits_sales_to_paid_or_pending(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $owner = User::factory()->create(['role' => 'owner']);
        $this->seedSales();
        Transaction::query()->where('customer', 'South Store')->update(['status' => 'Pending']);

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['status' => 'Paid']))
            ->assertOk()
            ->assertSee('North Store')
            ->assertDontSee('South Store')
            ->assertSee('₱550.00');

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['status' => 'Pending']))
            ->assertOk()
            ->assertSee('South Store')
            ->assertDontSee('North Store')
            ->assertSee('₱200.00');

        $this->actingAs($owner)
            ->get(route('owner.revenue', ['status' => 'Pending']))
            ->assertOk()
            ->assertSee('South Store')
            ->assertSee('Showing 1–1 of 1');
    }

    public function test_modal_history_is_a_fragment_without_app_layout(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->seedSales();

        $html = $this->actingAs($owner)
            ->get(route('owner.sales.history', ['modal' => 1, 'range' => 'today', 'status' => 'Paid']))
            ->assertOk()
            ->assertSee('sales-history-filters', false)
            ->assertSee('name="modal"', false)
            ->assertSee('value="1"', false)
            ->assertSee('data-auto-submit', false)
            ->assertSee('North Store')
            ->assertDontSee('data-page-body', false)
            ->assertDontSee('NB Farm', false)
            ->assertDontSee('<nav', false)
            ->getContent();

        $this->assertStringContainsString('modal=1', $html);
        $this->assertStringContainsString('range', $html);
        $this->assertStringContainsString('status', $html);
        $this->assertStringContainsString('name="from"', $html);
        $this->assertStringContainsString('name="to"', $html);
        $this->assertStringContainsString('sales-history-custom-fields', $html);
        $this->assertStringContainsString('sales-history-pagination', $html);
    }

    public function test_modal_keeps_custom_date_fields_when_the_range_is_not_custom(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->seedSales();

        $this->actingAs($owner)
            ->get(route('owner.sales.history', ['modal' => 1, 'range' => 'week']))
            ->assertOk()
            ->assertSee('sales-history-custom-fields', false)
            ->assertDontSee('sales-history-custom-fields is-open', false)
            ->assertSee('name="from"', false)
            ->assertSee('name="to"', false)
            ->assertSee('disabled', false);
    }

    public function test_modal_pagination_keeps_the_fragment_query(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);

        foreach (range(1, 6) as $index) {
            Transaction::query()->create($this->sale('Store '.$index, '2026-10-08', 10));
        }

        $this->actingAs($owner)
            ->get(route('owner.sales.history', ['modal' => 1, 'range' => 'today', 'page' => 1]))
            ->assertOk()
            ->assertSee('sales-history-pagination', false)
            ->assertSee('modal=1', false)
            ->assertDontSee('data-page-body', false);
    }

    public function test_full_page_history_is_not_a_modal_fragment(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->seedSales();

        $this->actingAs($manager)
            ->get(route('manager.sales.history', ['range' => 'today']))
            ->assertOk()
            ->assertSee('Revenue History')
            ->assertSee('data-page-body', false)
            ->assertDontSee('name="modal"', false)
            ->assertDontSee('id="revenueHistoryModal"', false);
    }

    public function test_sales_page_links_to_revenue_history(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $this->seedSales();

        $salesPage = $this->actingAs($owner)->get(route('owner.revenue'));

        $salesPage->assertOk();
        $salesPage->assertSee('Sales');
        $salesPage->assertSee('Revenue History');
        $salesPage->assertSee('js/revenue.js', false);
        $salesPage->assertSee('id="revenueHistoryModal"', false);
        $salesPage->assertSee('id="revenueHistoryContent"', false);
        $salesPage->assertSee(route('owner.sales.history', ['modal' => 1]), false);
        $salesPage->assertSee(route('owner.sales.history'), false);
    }

    public function test_dashboard_does_not_contain_the_sales_card(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $owner = User::factory()->create(['role' => 'owner']);

        $this->actingAs($manager)
            ->get(route('manager.dashboard'))
            ->assertOk()
            ->assertDontSee("This Month's Sales", false);

        $this->actingAs($owner)
            ->get(route('owner.dashboard'))
            ->assertOk()
            ->assertDontSee("This Month's Sales", false);
    }

    private function seedSales(): void
    {
        Transaction::query()->insert([
            $this->sale('North Store', '2026-10-08', 100),
            $this->sale('South Store', '2026-10-02', 200),
            $this->sale('West Store', '2026-09-15', 400),
            $this->sale('East Store', '2026-08-01', 50),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sale(string $customer, string $date, float $price): array
    {
        return [
            'customer' => $customer,
            'transaction_date' => $date,
            'quantity' => 1,
            'price' => $price,
            'status' => 'Paid',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
