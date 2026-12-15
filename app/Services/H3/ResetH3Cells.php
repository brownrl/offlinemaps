<?php

namespace App\Services\H3;

use App\Models\MapProcessingBatch;
use Illuminate\Support\Facades\DB;

class ResetH3Cells
{
    public function handle(): void
    {
        DB::transaction(function (): void {
            // Truncation locks the cell table before active batches are cancelled.
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('TRUNCATE TABLE h3_cells');
            } else {
                DB::table('h3_cells')->delete();
            }

            MapProcessingBatch::query()->whereIn('status', ['queued', 'processing'])->update([
                'status' => 'cancelled',
                'finished_at' => now(),
                'error_message' => 'Cancelled by an H3 cell reset.',
                'updated_at' => now(),
            ]);
        });
    }
}
