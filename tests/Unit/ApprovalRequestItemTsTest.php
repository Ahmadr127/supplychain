<?php

namespace Tests\Unit;

use App\Models\ApprovalRequestItem;
use Tests\TestCase;

class ApprovalRequestItemTsTest extends TestCase
{
    public function test_item_that_does_not_need_ts_is_never_waiting_for_ts(): void
    {
        $item = new ApprovalRequestItem([
            'needs_ts' => false,
            'ts_status' => 'pending',
            'ts_specification' => null,
        ]);

        $this->assertFalse($item->isWaitingForTs());
    }

    public function test_item_needing_ts_with_pending_status_is_waiting_for_ts(): void
    {
        $item = new ApprovalRequestItem([
            'needs_ts' => true,
            'ts_status' => 'pending',
            'ts_specification' => null,
        ]);

        $this->assertTrue($item->isWaitingForTs());
    }

    public function test_item_needing_ts_with_null_status_is_waiting_for_ts(): void
    {
        $item = new ApprovalRequestItem([
            'needs_ts' => true,
            'ts_status' => null,
            'ts_specification' => null,
        ]);

        $this->assertTrue($item->isWaitingForTs());
    }

    public function test_item_needing_ts_done_with_empty_specification_is_still_waiting(): void
    {
        $item = new ApprovalRequestItem([
            'needs_ts' => true,
            'ts_status' => 'done',
            'ts_specification' => '   ',
        ]);

        $this->assertTrue($item->isWaitingForTs());
    }

    public function test_item_needing_ts_done_with_specification_is_completed(): void
    {
        $item = new ApprovalRequestItem([
            'needs_ts' => true,
            'ts_status' => 'done',
            'ts_specification' => 'Processor i7, RAM 16GB, SSD 512GB',
        ]);

        $this->assertFalse($item->isWaitingForTs());
    }
}
