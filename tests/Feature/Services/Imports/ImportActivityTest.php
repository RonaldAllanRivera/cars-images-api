<?php

namespace Tests\Feature\Services\Imports;

use App\Models\ImportEvent;
use App\Models\User;
use App\Services\Imports\ImportActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

class ImportActivityTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    public function test_it_records_an_event_with_who_and_when(): void
    {
        $this->freezeSecond();
        $rob = User::factory()->create(['name' => 'Rob']);
        $import = $this->makeImport();

        app(ImportActivity::class)->record($import, ImportEvent::TYPE_PAUSED, 'Paused by Rob', ['x' => 1], $rob);

        $event = ImportEvent::sole();
        $this->assertSame($import->id, $event->csv_import_id);
        $this->assertSame('paused', $event->type);
        $this->assertSame('Paused by Rob', $event->message);
        $this->assertSame(['x' => 1], $event->details);
        $this->assertSame($rob->id, $event->user_id);
        $this->assertTrue($event->user->is($rob));
        $this->assertTrue($event->occurred_at->equalTo(now()));
    }

    public function test_events_come_back_in_time_order(): void
    {
        $import = $this->makeImport();
        $activity = app(ImportActivity::class);

        $activity->record($import, ImportEvent::TYPE_STARTED, 'Search started');
        $this->travel(1)->minutes();
        $activity->record($import, ImportEvent::TYPE_UNBLOCKED, 'Search resumed');

        $this->assertSame(['started', 'unblocked'], $import->events->pluck('type')->all());
    }

    public function test_deleting_an_import_deletes_its_events(): void
    {
        $import = $this->makeImport();
        app(ImportActivity::class)->record($import, ImportEvent::TYPE_STARTED, 'Search started');

        $import->delete();

        $this->assertSame(0, ImportEvent::count());
    }
}
