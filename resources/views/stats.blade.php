<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Offline Maps Stats</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, sans-serif; color: #17212b; background: #f5f7f8; }
        body { margin: 0; padding: 2rem; }
        main { max-width: 1000px; margin: 0 auto; }
        h1 { font-size: 1.8rem; margin-bottom: .35rem; }
        p { color: #526170; }
        .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 1rem; margin: 1.5rem 0 2rem; }
        .card, table { background: white; border: 1px solid #dfe5e9; border-radius: .65rem; }
        .card { padding: 1.1rem; }
        .label { font-size: .85rem; color: #526170; }
        .value { display: block; font-size: 1.8rem; font-weight: 650; margin-top: .3rem; }
        table { border-collapse: collapse; width: 100%; overflow: hidden; }
        th, td { padding: .8rem 1rem; border-bottom: 1px solid #e8ecef; text-align: left; font-size: .9rem; }
        th { color: #526170; font-weight: 600; }
        tr:last-child td { border-bottom: 0; }
        .reset { margin: 2rem 0; padding: 1.1rem; border: 1px solid #dfe5e9; border-radius: .65rem; background: white; }
        .reset h2 { margin-top: 0; }
        .reset form { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; }
        .reset label { display: grid; gap: .3rem; }
        .reset input, .reset button { font: inherit; padding: .55rem .8rem; border: 1px solid #bdc7cf; border-radius: .35rem; }
        .reset button { color: white; background: #a32323; border-color: #a32323; cursor: pointer; }
        .notice { color: #17613c; }
        .error { color: #a32323; }
    </style>
</head>
<body>
<main>
    <h1>Offline Maps</h1>
    <p>Map generation service status</p>

    <section class="cards" aria-label="Map generation statistics">
        <div class="card"><span class="label">Cells with a tile</span><strong class="value">{{ number_format($processedCells) }}</strong></div>
        <div class="card"><span class="label">Queue job runs</span><strong class="value">{{ number_format($queueJobsRun) }}</strong></div>
        <div class="card"><span class="label">Overpass.ch calls</span><strong class="value">{{ number_format($overpassCalls) }}</strong></div>
        <div class="card"><span class="label">Average batch processing</span><strong class="value">{{ $averageProcessingTime === null ? '—' : number_format($averageProcessingTime / 1000, 2).' s' }}</strong></div>
        <div class="card"><span class="label">Queued cells</span><strong class="value">{{ number_format($queuedCells) }}</strong></div>
        <div class="card"><span class="label">Failed cells</span><strong class="value">{{ number_format($failedCells) }}</strong></div>
    </section>

    <section class="reset" aria-labelledby="reset-heading">
        <h2 id="reset-heading">Clear H3 cells</h2>
        <p>Truncate all cell records and cancel their active batches. Stored tile files and usage history are kept.</p>
        @if (session('status'))
            <p class="notice" role="status">{{ session('status') }}</p>
        @endif
        @if ($canReset)
            <form method="POST" action="{{ route('stats.cells.destroy') }}" onsubmit="return confirm('Clear all H3 cell records? This cannot be undone.');">
                @csrf
                @method('DELETE')
                <label>Reset token <input type="password" name="password" required autocomplete="current-password"></label>
                <button type="submit">Clear all H3 cells</button>
            </form>
            @error('password')
                <p class="error" role="alert">{{ $message }}</p>
            @enderror
        @else
            <p>Set MAP_STATS_RESET_TOKEN to enable this action.</p>
        @endif
    </section>

    <h2>Recent batches</h2>
    <table>
        <thead><tr><th>Created</th><th>Status</th><th>Cells</th><th>Runs</th><th>Overpass calls</th><th>Duration</th></tr></thead>
        <tbody>
        @forelse ($recentBatches as $batch)
            <tr>
                <td>{{ $batch->created_at->format('Y-m-d H:i:s') }}</td>
                <td>{{ $batch->status }}</td>
                <td>{{ $batch->cell_count }}</td>
                <td>{{ $batch->attempt_count }}</td>
                <td>{{ $batch->overpass_calls_count }}</td>
                <td>{{ $batch->processing_time_ms === null ? '—' : number_format($batch->processing_time_ms / 1000, 2).' s' }}</td>
            </tr>
        @empty
            <tr><td colspan="6">No map batches have run yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</main>
</body>
</html>
