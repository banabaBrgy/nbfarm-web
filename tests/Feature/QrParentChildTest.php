<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchItem;
use App\Models\InventoryItem;
use App\Models\Production;
use App\Models\QrRecord;
use App\Models\QrScanDraft;
use App\Models\QrTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QrParentChildTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_makes_one_parent_and_one_tray_qr_per_tray(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)
            ->post(route('staff.qr.generate'), [
                'batch_id' => 1,
                'trays' => 15,
                'egg_size' => 'Small',
            ])
            ->assertRedirect();

        $parent = QrRecord::query()->where('qr_code', 'QR-B1-S')->firstOrFail();

        $this->assertTrue($parent->isParent());
        $this->assertSame(15, $parent->sizeTotal('Small'));
        $this->assertSame(15, $parent->children()->count());
        $this->assertSame(1, (int) $parent->children()->reorder('qr_code')->value('tray_count'));
        $this->assertSame(1, (int) $parent->children()->reorder('qr_code', 'desc')->value('tray_count'));
        $this->assertSame('QRS-B1-T015', $parent->children()->reorder('qr_code', 'desc')->value('qr_code'));

        $this->actingAs($staff)
            ->get(route('staff.qr.create', ['record' => $parent->id, 'egg_size' => 'Small']))
            ->assertOk()
            ->assertSee('QR-B1-S', false)
            ->assertSee('QRS-B1-T001', false)
            ->assertSee('View Tray QRs', false)
            ->assertSee('QRS-B1-T015', false)
            ->assertSee('>Small</span>', false)
            ->assertDontSee('batch-qr-size-tabs', false);
    }

    public function test_same_batch_gets_a_parent_qr_per_size(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)->post(route('staff.qr.generate'), [
            'batch_id' => 2,
            'trays' => 4,
            'egg_size' => 'Small',
        ]);
        $this->actingAs($staff)->post(route('staff.qr.generate'), [
            'batch_id' => 2,
            'trays' => 6,
            'egg_size' => 'Large',
        ]);

        $this->assertSame(2, QrRecord::query()->where('qr_kind', QrRecord::KIND_PARENT)->count());
        $this->assertTrue(QrRecord::query()->where('qr_code', 'QR-B2-S')->exists());
        $this->assertTrue(QrRecord::query()->where('qr_code', 'QR-B2-L')->exists());
        $this->assertSame(10, QrRecord::query()->where('qr_kind', QrRecord::KIND_CHILD)->count());
        $this->assertSame(4, QrRecord::query()->where('qr_code', 'like', 'QRS-B2-T%')->count());
        $this->assertSame(6, QrRecord::query()->where('qr_code', 'like', 'QRL-B2-T%')->count());
        $this->assertSame(1, (int) QrRecord::query()->where('qr_code', 'QRS-B2-T004')->value('tray_count'));
        $this->assertSame(1, (int) QrRecord::query()->where('qr_code', 'QRL-B2-T006')->value('tray_count'));
    }

    public function test_scanning_a_child_qr_is_rejected_on_harvest(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $family = $this->family($staff, 5);
        $child = $family->children()->orderBy('qr_code')->first();

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => $child->qr_code])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Tray QRs are for owner dispatch only. Scan the batch QR to record harvest.');

        $this->assertSame(0, QrTransaction::query()->count());
        $this->assertSame(0, QrScanDraft::query()->count());
    }

    public function test_scanning_the_parent_saves_the_full_batch_trays(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $family = $this->family($staff, 8);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => $family->qr_code])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('trays', 8)
            ->assertJsonPath('eggs', 240);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.commit'), ['qr_code' => $family->qr_code])
            ->assertOk()
            ->assertJsonPath('saved.eggs', 240);

        $this->assertSame(240, (int) Production::query()->value('small_eggs'));
        $this->assertSame(0, $family->children()->whereNotNull('harvested_at')->count());

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => $family->qr_code])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'All trays for this batch were already scanned.');
    }

    public function test_dispatch_child_qr_cannot_load_a_different_tray_count(): void
    {
        $this->stock(['small_eggs' => 90]);
        $staff = User::factory()->create(['role' => 'staff']);
        $child = $this->family($staff, 3)->children()->reorder('qr_code')->first();
        $dispatch = $this->pendingOrder('Store C', 'Small', 2);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $child->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertNull($child->fresh()->dispatched_at);
        $this->assertSame(0, (int) $dispatch->items()->value('loaded_quantity'));
    }

    public function test_each_size_parent_scan_records_that_size_only(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $this->family($staff, 3, 'Small');
        $this->family($staff, 2, 'Medium');

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => 'QR-B1-S'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('size', 'Small')
            ->assertJsonPath('trays', 3)
            ->assertJsonPath('eggs', 90);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.commit'), ['qr_code' => 'QR-B1-S'])
            ->assertOk()
            ->assertJsonPath('saved.eggs', 90);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => 'QR-B1-M'])
            ->assertOk()
            ->assertJsonPath('size', 'Medium')
            ->assertJsonPath('trays', 2)
            ->assertJsonPath('eggs', 60);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.commit'), ['qr_code' => 'QR-B1-M'])
            ->assertOk();

        $this->assertSame(90, (int) Production::query()->value('small_eggs'));
        $this->assertSame(60, (int) Production::query()->value('medium_eggs'));
    }

    public function test_legacy_batch_parent_qr_is_rejected_on_harvest(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $this->family($staff, 3);

        QrRecord::query()->create([
            'batch_id' => 1,
            'qr_code' => 'QR-B1',
            'qr_kind' => QrRecord::KIND_PARENT,
            'qr_date' => today()->toDateString(),
            'egg_size' => 'Small',
            'tray_count' => 3,
            'eggs_per_tray' => 30,
        ]);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => 'QR-B1'])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'Scan the size batch QR (QR-B1-S for Small), not QR-B1.'
            );
    }

    public function test_size_code_harvest_is_rejected_when_a_family_exists(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $this->family($staff, 5);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => 'QRS-B1'])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'message',
                'Use the batch QR (QR-B1-S) to record harvest, not QRS-B1.'
            );
    }

    public function test_legacy_size_codes_still_scan(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $record = QrRecord::issueSizeCode(1, 'Large', 4);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => $record->qr_code])
            ->assertOk()
            ->assertJsonPath('eggs', 120);

        $this->actingAs($staff)
            ->postJson(route('staff.scan.commit'), ['qr_code' => $record->qr_code])
            ->assertOk()
            ->assertJsonPath('saved.eggs', 120);
    }

    public function test_dispatch_child_qr_loads_its_tray_count_and_cannot_repeat(): void
    {
        $this->stock(['small_eggs' => 90]);
        $staff = User::factory()->create(['role' => 'staff']);
        $family = $this->family($staff, 3);
        $childTwo = $family->children()->reorder('qr_code')->skip(1)->first();
        $dispatch = $this->pendingOrder('Store A', 'Small', 2);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.resolve'), [
                'qr_code' => $childTwo->qr_code,
            ])
            ->assertOk()
            ->assertJsonPath('qr.trays_per_scan', 1)
            ->assertJsonPath('qr.size', 'Small')
            ->assertJsonPath('qr.batch_id', 1)
            ->assertJsonPath('qr.eggs', 30);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $childTwo->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result.added_trays', 1);

        $this->assertNotNull($childTwo->fresh()->dispatched_at);
        $this->assertSame(1, (int) $family->fresh()->familySizes()->value('dispatched_trays'));
        $this->assertSame(2, $family->fresh()->sizeRemaining('Small'));

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $childTwo->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_dispatch_parent_qr_loads_the_entire_remaining_batch_and_cannot_be_edited(): void
    {
        $this->stock(['small_eggs' => 150]);
        $staff = User::factory()->create(['role' => 'staff']);
        $family = $this->family($staff, 5);
        $dispatch = $this->pendingOrder('Store B', 'Small', 5);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.resolve'), [
                'qr_code' => $family->qr_code,
            ])
            ->assertOk()
            ->assertJsonPath('qr.trays_per_scan', 5)
            ->assertJsonPath('qr.size', 'Small')
            ->assertJsonPath('qr.kind', 'parent')
            ->assertJsonPath('qr.locked', true);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $family->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 4,
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(0, $family->children()->whereNotNull('dispatched_at')->count());

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $family->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 5,
            ])
            ->assertOk()
            ->assertJsonPath('result.completed', true)
            ->assertJsonPath('result.added_trays', 5);

        $this->assertSame(0, $family->fresh()->sizeRemaining('Small'));
        $this->assertSame(0, $family->undispatchedChildren()->count());
    }

    public function test_dispatch_parent_qr_rejects_when_order_needs_fewer_trays(): void
    {
        $this->stock(['small_eggs' => 150]);
        $staff = User::factory()->create(['role' => 'staff']);
        $family = $this->family($staff, 5);
        $dispatch = $this->pendingOrder('Store C', 'Small', 3);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $family->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 5,
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(0, (int) $dispatch->items()->value('loaded_quantity'));
        $this->assertSame(0, $family->children()->whereNotNull('dispatched_at')->count());
    }

    public function test_size_parent_qr_dispatches_that_size_when_the_batch_has_another_size(): void
    {
        $this->stock(['small_eggs' => 90, 'medium_eggs' => 90]);
        $staff = User::factory()->create(['role' => 'staff']);
        $small = $this->family($staff, 3, 'Small');
        $this->family($staff, 3, 'Medium');
        $dispatch = $this->pendingOrder('Store D', 'Small', 3);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.resolve'), [
                'qr_code' => $small->qr_code,
            ])
            ->assertOk()
            ->assertJsonPath('qr.size', 'Small')
            ->assertJsonPath('qr.trays_per_scan', 3)
            ->assertJsonPath('qr.details', 'full');

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $small->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('result.added_trays', 3);
    }

    public function test_dispatch_size_code_is_rejected_when_a_family_exists(): void
    {
        $this->stock(['small_eggs' => 90]);
        $staff = User::factory()->create(['role' => 'staff']);
        $this->family($staff, 3);
        $dispatch = $this->pendingOrder('Store E', 'Small', 2);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => 'QRS-B1',
                'dispatch_id' => $dispatch->id,
                'trays' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_regenerating_fewer_trays_clamps_dispatched_remaining(): void
    {
        $this->stock(['small_eggs' => 300]);
        $staff = User::factory()->create(['role' => 'staff']);
        $family = $this->family($staff, 10);
        $child = $family->children()->reorder('qr_code')->skip(4)->first();
        $dispatch = $this->pendingOrder('Store F', 'Small', 10);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $child->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 1,
            ])
            ->assertOk();

        $this->actingAs($staff)
            ->post(route('staff.qr.generate'), [
                'batch_id' => 1,
                'trays' => 3,
                'egg_size' => 'Small',
            ])
            ->assertRedirect();

        $family = $family->fresh();
        $this->assertSame(3, $family->sizeTotal('Small'));
        $this->assertSame(2, $family->sizeRemaining('Small'));
        $this->assertTrue($family->children()->where('qr_code', $child->qr_code)->exists());
    }

    public function test_one_tray_batch_has_parent_and_one_child(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $family = $this->family($staff, 1);
        $child = $family->children()->first();

        $this->assertSame(1, $family->children()->count());
        $this->assertSame(1, (int) $child->tray_count);
        $this->assertSame(1, $family->sizeTotal('Small'));

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => $family->qr_code])
            ->assertOk()
            ->assertJsonPath('trays', 1)
            ->assertJsonPath('eggs', 30);
    }

    public function test_next_day_parent_harvest_resets_dispatch_remaining(): void
    {
        $this->stock(['small_eggs' => 150]);
        $staff = User::factory()->create(['role' => 'staff']);
        $this->trays();
        $family = $this->family($staff, 5);
        $dispatch = $this->pendingOrder('Store H', 'Small', 5);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $family->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 5,
            ])
            ->assertOk();

        $this->assertSame(0, $family->fresh()->sizeRemaining('Small'));

        $this->travel(1)->day();

        $this->actingAs($staff)
            ->postJson(route('staff.scan.store'), ['qr_code' => $family->qr_code])
            ->assertOk();
        $this->actingAs($staff)
            ->postJson(route('staff.scan.commit'), ['qr_code' => $family->qr_code])
            ->assertOk();

        $this->assertSame(5, $family->fresh()->sizeRemaining('Small'));

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.resolve'), [
                'qr_code' => $family->qr_code,
            ])
            ->assertOk()
            ->assertJsonPath('qr.trays_per_scan', 5);
    }

    public function test_parent_dispatch_after_child_scan_uses_remaining_trays(): void
    {
        $this->stock(['small_eggs' => 150]);
        $staff = User::factory()->create(['role' => 'staff']);
        $family = $this->family($staff, 5);
        $child = $family->children()->reorder('qr_code')->first();
        $dispatch = $this->pendingOrder('Store G', 'Small', 5);

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.apply'), [
                'qr_code' => $child->qr_code,
                'dispatch_id' => $dispatch->id,
                'trays' => 1,
            ])
            ->assertOk();

        $this->actingAs($this->owner())
            ->postJson(route('owner.dispatch.scan.resolve'), [
                'qr_code' => $family->qr_code,
            ])
            ->assertOk()
            ->assertJsonPath('qr.trays_per_scan', 4)
            ->assertJsonPath('qr.eggs', 120)
            ->assertJsonPath('qr.details', 'full');
    }

    private function family(User $staff, int $trays, string $size = 'Small'): QrRecord
    {
        $this->actingAs($staff)
            ->post(route('staff.qr.generate'), [
                'batch_id' => 1,
                'trays' => $trays,
                'egg_size' => $size,
            ])
            ->assertRedirect();

        return QrRecord::query()->where('qr_code', QrRecord::parentCode(1, $size))->firstOrFail();
    }

    private function trays(): void
    {
        InventoryItem::create([
            'item_name' => 'Egg Trays',
            'unit' => 'pcs',
            'current_stock' => 500,
            'min_level' => 10,
            'daily_stock' => 500,
        ]);
    }

    private function owner(): User
    {
        return User::factory()->create(['role' => 'owner']);
    }

    private function stock(array $overrides = []): void
    {
        $row = array_merge([
            'production_date' => today()->toDateString(),
            'batch_id' => 1,
            'small_eggs' => 0,
            'medium_eggs' => 0,
            'large_eggs' => 0,
            'extra_large_eggs' => 0,
            'cracked_eggs' => 0,
            'eggs_produced' => 0,
        ], $overrides);

        if (! array_key_exists('eggs_produced', $overrides)) {
            $row['eggs_produced'] = (int) $row['small_eggs']
                + (int) $row['medium_eggs']
                + (int) $row['large_eggs']
                + (int) $row['extra_large_eggs']
                + (int) $row['cracked_eggs'];
        }

        DB::table('production')->insert($row);
    }

    private function pendingOrder(string $recipient, string $size, int $quantity): Dispatch
    {
        $dispatch = Dispatch::create([
            'recipient' => $recipient,
            'contact' => '09171234567',
            'address' => 'Lipa City',
            'dispatch_date' => today()->toDateString(),
            'price' => 100 * $quantity,
            'status' => 'Pending',
        ]);
        DispatchItem::create([
            'dispatch_id' => $dispatch->id,
            'size' => $size,
            'quantity' => $quantity,
            'loaded_quantity' => 0,
        ]);

        return $dispatch;
    }
}
