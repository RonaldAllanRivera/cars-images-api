<?php

namespace Tests\Unit;

use App\Enums\ImportStatus;
use PHPUnit\Framework\TestCase;

class ImportStatusTest extends TestCase
{
    public function test_labels_and_activity(): void
    {
        $this->assertSame('Queued', ImportStatus::Queued->label());
        $this->assertTrue(ImportStatus::Queued->isActive());
        $this->assertTrue(ImportStatus::Running->isActive());
        $this->assertFalse(ImportStatus::Paused->isActive());
        $this->assertFalse(ImportStatus::Cancelled->isActive());
        $this->assertFalse(ImportStatus::Finished->isActive());
    }
}
