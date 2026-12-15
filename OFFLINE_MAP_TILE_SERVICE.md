# Offline Map Tile Service

**Status:** The Laravel request, queue, tile, and stats flow is implemented, along with an emulator prototype. It uses H3 resolution 7 and H3D1+zlib tiles. A local seven-cell Brussels batch now completes within a 192 MiB PHP memory limit and produces road segments. The emulator has reached the deployed API, but the currently deployed worker still fails on Overpass response memory; the updated local parser needs a deployment before that emulator request can be repeated against the fixed worker. Physical hardware and final map styling remain unverified.

## Purpose

This Laravel application will gradually prepare and serve compact offline map cells for a simple cycling and hiking device. The device asks for cells as it travels, stores received files on its SD card, and builds up a local history of visited areas. The initial service is personal scale, likely one device and perhaps a few; it reuses prepared cells and generates missing ones on demand instead of prebuilding a continent.

The first implementation is server-side. The device is expected to be a LilyGO T5 e-ink board, so the map should remain a small, high-contrast line drawing that is inexpensive to transfer, store, decode, and refresh.

## Product and map goals

- Show streets, roads, cycling paths, and walking paths that help the rider recognize junctions and nearby route choices. Include useful branches near the rider; the base map should not be limited to the GPX route itself.
- Omit general points of interest, building names, and street names from the initial scope. Town or village labels may be useful in the overview later.
- The map shows street and path lines on white. It excludes motorways, trunk roads, service roads, pedestrian areas, and tagged sidewalks and crossings. The selected highway classes are documented under Tile contents below.
- Keep the GPX route or recorded track visible even when the base-map cell is missing. Draw the base map when it arrives.
- The expected normal screen view covers roughly 200–300 metres. A fixed overview of roughly 4–5 kilometres is being considered, with an automatic return to the normal view after about 10 seconds. These are device interaction assumptions to confirm on hardware.
- H3 cell resolution controls the geographic size of a cache cell; it does not control road detail or screen zoom. The device may display only part of one H3 cell or need several cells for one view. The hexagons are storage and delivery units, not shapes to draw on screen.

## Current design direction

- Use an H3 cell ID at resolution 7 as the working cache unit. This is a starting point to validate against the device’s screen, storage, and movement patterns.
- Store metadata for each individual cell in PostgreSQL. Store each completed binary cell as a file, not in a database BLOB.
- Use Overpass.ch with one request-scoped batch. Combine only the requested cell and its missing or expired immediate neighbors into one query. Keep batches from separate requests separate, even when their bounding boxes overlap. The server clips returned geometry and writes separate cell files.
- Request XML with out body geom(bbox) so the response contains both highway tags and way coordinates. Tags-only output omitted coordinates in a live check. Stream the XML from a temporary response file with XMLReader, keep only highway values and coordinates in memory, and delete the temporary file immediately after parsing.
- Keep one to two years as the initial tile freshness range to evaluate. Retain a compatible old tile while a refresh runs.
- Use a local public filesystem disk during development. For Laravel Cloud, use a public S3-compatible Object Storage bucket for tile files and PostgreSQL for cell and batch metadata. `MAP_TILE_DISK` must match the bucket's Laravel disk name. The bucket must be public because `/map` returns direct tile URLs; do not set per-object public ACLs on Cloudflare R2.
- Generate cells on demand. A device request warms the requested cell and, at most, its immediate neighbor ring. Jobs must not recursively request another neighbor ring.

## H3 cells and the 5-kilometre view

A latitude/longitude is mapped to the H3 cell containing that point at the chosen resolution. Neighbor lookup is then done by H3 cell ID. Resolution 7 describes cell scale, not a map-detail level: a cell can contain all selected road and path features, regardless of which fixed screen view is active.

The local seven-cell prototype used a resolution 7 center cell plus its six immediate neighbors. Their combined cell area was about 31.17 km², and their enclosing query bounds were about 7.03 × 6.82 km. Thus a seven-cell ring is not a precise 5 × 5 km square or a guaranteed 5-kilometre view. The visible overview should be drawn from whichever cells intersect the screen bounds. H3 cell areas and shapes vary somewhat by location.

Clip or otherwise split line geometry at H3 boundaries, with a small shared edge allowance if needed, so a road crossing between cells does not look broken when neighboring files are displayed together.

## Request and generation flow

1. The device requests a specific H3 cell.
2. Laravel checks the cell record and file. A fresh ready file is returned immediately.
3. On a real device request, Laravel also checks the immediate neighbors. It queues eligible cells from this request together; the job does not expand the ring again.
4. Laravel groups the missing or expired cells from this request's requested cell and immediate-neighbor ring into one map-data batch. It does not merge cells from separate requests.
5. One serialized Overpass request fetches the selected OSM features for the batch. The result is clipped into individual H3 cell geometries, simplified, encoded, compressed, validated, and stored as separate tile files. All cells from the fetch should record the same OSM data timestamp.
6. Each cell record is marked ready only after its new file has been written and validated. Later requests reuse that file without querying Overpass again.

A batch may produce more cell files than the device asked for directly. This amortizes one Overpass request across the requested cell and its pending neighbors. New work from each request goes into its own batch. If a cell is already queued or processing, its existing state prevents duplicate work for that cell; other missing cells from the new request stay in the new request's batch.

## Overpass query budget and batching

The Overpass.ch Free plan currently publishes these limits: 10,000 requests per month, 30 requests per minute, one parallel query, up to 60 seconds per query, and a 256 MiB maximum query-memory setting. Check the provider’s current plan before launch because limits can change. Overpass.ch documents HTTP 429 responses for rate, concurrency, and monthly-quota limits, plus HTTP 503 when the service is busy. Respect the returned Retry-After value on rate-limited or busy responses.

These limits make batching and de-duplication part of the service design:

- Use a single shared Overpass request lane across all queue workers and application instances. A single-worker queue or a shared lock/semaphore can enforce the one-request limit. A per-job unique ID alone does not prevent different batches from running concurrently.
- Keep Overpass network fetches serialized. Local clipping, simplification, encoding, and storage of the fetched batch may run independently after the response is received.
- Prefer one bounding-box query around the pending cells from a single request as the initial approach. It may include some area outside the hexagons, but one result can be clipped into all member cells.
- Overpass QL also supports polygon selection, so an individual cell or a sparse batch can use polygon geometry if that materially reduces returned data. Polygon selection does not remove the need to clip ways locally; line features can cross cell boundaries, and a way may extend beyond the selected area.
- Filter by the needed OSM feature classes in the query. Keep each query scoped to one request's neighborhood. If a dense area still exceeds the query time, memory, or response-size limits, split that request's work into smaller pieces and retry.
- The current batch query is one highway-filtered bounding-box request. It uses XML out body geom because Overpass's tags-only output omitted way coordinates in the live test. The worker streams XML instead of decoding a full JSON document, stores only highway values and coordinates in memory, and removes the temporary response file after parsing.
- Do not query again for a healthy cell with the current source, style, and format versions. Reuse prepared results, keep separate requests in separate batches, and record provider usage and failures so monthly usage is visible.
- Back off on 429 and 503 responses, honor Retry-After, and avoid rapid repeated polling from the device. If a batch is waiting for provider capacity, leave it queued and return an appropriate retry hint.
- Keep the Overpass.ch API key in server-side environment configuration. Never include it in firmware, tile files, client responses, or logs.

If this service grows beyond a small personal workload or needs more predictable generation capacity, evaluate processing regional PBF extracts or a prepared PostGIS dataset locally instead of relying on a hosted Overpass request for each new area.

## Initial Laravel API

- `GET /map?lat=<latitude>&lng=<longitude>` validates coordinate ranges, maps the point to H3 resolution 7, records the center cell and its six immediate neighbors, and queues missing or expired cells.
- Requests are limited to 10 per minute per client IP. The route is unauthenticated for the first trial.
- Each request creates at most one batch from the missing or expired cells in its requested cell and six immediate neighbors. Separate requests are never merged, even if they are nearby. Cells already queued or processing are not queued again. One queue job makes one Overpass request for its batch and never expands its neighbor ring.
- The response is JSON. It includes the requested cell, statuses and public tile URLs for cells that are ready, the H3D1+zlib format identifier, OpenStreetMap attribution, and a retry hint when generation is pending.
- `GET /stats` displays tile-bearing cell count, queued and failed cells, total queue job attempts, Overpass.ch call attempts, average batch processing time, and recent batch details. It is currently unauthenticated like the map route.
- The stats page can truncate `h3_cells` with `MAP_STATS_RESET_TOKEN`. Enter the token in the reset form and confirm. Active batches are cancelled; old jobs cannot repopulate the cleared cells. Stored tile objects and batch/Overpass history are retained. The next map requests generate new cells.

## HTTP response behavior

| Situation | Response | Meaning |
| --- | --- | --- |
| Requested tile is ready and fresh | 200 OK with JSON metadata and its public `tile_url` | The device can download and use the cell file. |
| A compatible tile exists but is expired and refreshing | 200 OK with the old tile URL and `stale: true` | The device can use the previous cell while the refresh runs. |
| Requested tile has never been built and is queued or processing | 202 Accepted with status information and `Retry-After` | Work is queued or underway; no tile is ready yet. |
| Repeated generation failure is in its backoff window | 503 Service Unavailable with `Retry-After` | The device should wait before retrying. |

For 202, return a Retry-After header and, if useful, a status URL. Set the hint from queue and provider state rather than permanently hard-coding a two-minute wait. Repeated checks for the same cell should reuse existing queued or running work. A ready requested cell should be returned without waiting for its neighbors.

## Database records, batches, and job safety

Keep a database row for each H3 cell. Candidate cell fields:

- H3 cell ID and resolution
- processing state, such as queued, processing, ready, or failed
- object-storage disk and key, checksum, and size when ready
- OSM data timestamp or source snapshot identifier
- tile-format and map-style versions
- created_at and updated_at
- generated_at and expires_at
- last_requested_at
- processing start time and a brief failure reason when relevant

A separate batch record is useful for tracking the grouped query and avoiding duplicate fetches. It can hold the query area or stable query signature, member cell IDs, status, attempt count, OSM timestamp, and provider response details. Do not store large OSM responses or binary tiles in PostgreSQL.

Use unique cell identity for the H3 ID plus the source-data, format, and style versions. Protect both cell creation and batch dispatch from races so simultaneous requests do not create duplicate jobs. Keep tile availability distinct from refresh-job state: an expired tile can remain available while its replacement is queued or running.

Use generated_at or expires_at to determine age. updated_at describes the database record’s latest change and can advance when a job starts or fails; it should not reset the freshness lifetime. The first implementation defaults to two years and permits overriding this with `MAP_TILE_FRESHNESS_YEARS`.

## Storage and freshness

Use PostgreSQL for state and metadata, and file/object storage for tile binaries.

- Local development: Laravel local filesystem disk.
- Laravel Cloud deployment: Laravel Cloud Object Storage, an S3-compatible service powered by Cloudflare R2. Keep the bucket private and serve authorized tile responses through Laravel unless a later device-delivery design calls for short-lived URLs.
- Use Laravel’s Storage facade so the application can select the appropriate disk through environment configuration.
- Write each cell to `tiles/{cell}.h3d.zlib`, overwriting that object on regeneration. The public URL is determined by the cell ID and the storage base URL.
- Record a checksum and byte size to support integrity checks and device caching.

The initial freshness policy to evaluate is one to two years per generated cell. An expired cell with a compatible old file remains usable while a refresh runs. If the tile format changes incompatibly, the old tile is not a valid fallback for a device that cannot read it.

## Tile contents and binary format

The current implementation writes `H3D2+zlib` vector line tiles. The header stores the H3 index and the cell center latitude and longitude as signed, little-endian integers in degrees multiplied by 10,000,000. Each clipped segment stores a class byte and delta-encoded local metre coordinates. The device projects its GPS position relative to the cell center and uses that offset to center the view on the rider. Tiles with the earlier format are regenerated on request. The object filename stays the same. Keep the payload suitable for a slow-refresh e-ink display and modest device CPU:

- Selected streets, roads, and cycling or walking paths, classified by importance
- Branches and nearby alternatives that help the rider recognize an intersection or path split
- Enough geometry for the normal view and fixed overview, with simplification or filtering appropriate to each
- Optional town or village labels in the overview, if their value justifies the extra bytes

Street names, building names, and general points of interest are out of scope for the first version. The current implementation includes these OSM `highway` values and stores only class IDs and geometry in tile files:

| Class ID | OSM `highway` values |
| ---: | --- |
| 0 | `primary`, `primary_link` |
| 1 | `secondary`, `secondary_link` |
| 2 | `tertiary`, `tertiary_link` |
| 3 | `unclassified`, `residential`, `living_street`, `road` |
| 5 | `cycleway`, `track`, `path`, `footway`, `pedestrian`, `bridleway` |

Motorway, trunk, and service classes are excluded. Ways tagged `area=yes` or `footway=sidewalk`, `crossing`, or `traffic_island` are excluded. The prototype draws each remaining way as a one-pixel line. Separately mapped carriageways and genuine parallel paths can still appear as separate lines. Style version 2 regenerates older tiles on request. H3 does not require any particular binary encoding. The existing LZM work and OpenTrailPaper’s EBM format remain references; the small H3D1 prototype is the current implementation, not yet validated on hardware. General-purpose PMTiles, MVT, or MLT-style stacks currently look more complex than this embedded display needs, so they are not the default direction unless they provide a concrete benefit.

## Prototype evidence

The separate local demo queried one bounding box for a resolution 7 center cell and its six neighbors, then clipped the response into seven files. In that Nieuwrode sample:

- Overpass JSON response: about 1.67 MB
- Selected ways: 2,940
- Seven uncompressed prototype binary files: about 33.5 KB total
- Seven zlib-compressed files: about 23.1 KB total, roughly 2.7–4.4 KB per cell
- Initial fetch plus conversion: about 3.5 seconds; converting the cached response for all seven cells: about 0.3 seconds

These figures are a small-area prototype measurement, not a global size or performance guarantee. The demo used an experimental H3D1 binary with zlib and a single simplification setting; it did not implement LZM, EBM, town labels, or a finished pair of screen-specific levels of detail. The separate local demo directory contains the build script and tile-size report; it is outside this Laravel repository. A later Laravel run around central Brussels fetched a 31.3 MB XML response for seven cells in 16.9 seconds and completed the batch in 21.2 seconds under a 192 MiB PHP memory limit. It wrote seven tiles, each 30–66 KB, with roughly 3,600–8,700 road segments. This is one local measurement, not a performance guarantee. Laravel records each Overpass attempt, reads the key from `OVERPASS_CH_KEY`, respects `Retry-After` for 429 and 503 responses, and removes the temporary XML response after parsing; only the compact highway-and-coordinate arrays remain in memory during tile construction.

## First Laravel implementation

The initial server-side milestone is implemented in this repository:

1. `H3Cell`, `MapProcessingBatch`, and `OverpassCall` models record cell lifecycle, batch attempts, and provider calls.
2. The `/map` endpoint validates coordinates, indexes resolution 7, warms one neighbor ring, and queues the missing cells from that request in a request-scoped batch.
3. Queue middleware serializes Overpass work with a shared cache lock. Provider 429 and 503 responses honor `Retry-After`; other failures retry with backoff.
4. The worker fetches one bounding-box query per batch, clips and simplifies road lines into H3 cells, encodes H3D2, compresses it, and overwrites the fixed tile file for each cell.
5. The Overpass XML is temporarily streamed to disk to avoid holding a second full response in memory. The file is deleted after parsing; the cell metadata records the new checksum after the tile is written.
6. `MAP_TILE_DISK` selects the local public disk or the named Laravel Cloud public bucket disk. The cell row stores the disk, object path, URL, checksum, size, source timestamp, and expiry.
7. `/stats` reports processed tiles, job attempts, Overpass calls, average batch duration, and recent batches.

H3 indexing, neighbor disks, cell centers, and exact cell boundaries use Uber's `h3-js` package through the standalone `scripts/h3-bridge.bundle.mjs`. It is built from `scripts/h3-bridge.mjs` with `npm run build:h3`, then committed so Laravel Cloud does not need `node_modules` at runtime. Rebuild the bundle whenever the source bridge or H3 package version changes. PHP invokes the bundle with Laravel's process API; `MAP_NODE_BINARY` can override the `node` executable name. This avoids PHP FFI and keeps the H3 calculations exact around pentagons and icosahedron face boundaries. The bridge handles small JSON requests only and does not persist data. The bundled dependency's Apache license is in `licenses/h3-js-LICENSE.txt`.

The emulator prototype downloads tiles over Wi-Fi, saves them to the TF card, and draws them around the current GPS position. It redraws after approximately 15 metres of movement. SD-card indexing and eviction, zoom controls, and route/track overlays remain future work. Keep the API behavior compatible with the device showing its route or track while a base-map cell is pending.

## Decisions still to make

- Should the file carry two simplified detail levels, or should the device select features from one geometry set?
- Should the first data source remain Overpass.ch, and at what usage level should a regional PBF or PostGIS pipeline replace it?
- What device authentication and tile-cache validation protocol should the API use?
- How should OSM attribution and ODbL obligations appear in the device and service?
- Should separately mapped carriageways or parallel paths be combined for display after visual review?
- Does the H3D2 decoder and the chosen one-ring coverage work well on the LilyGO T5 at both device zoom settings?

## References

- [Overpass.ch plans and limits](https://overpass.ch/pricing)
- [Overpass.ch API documentation, errors, and caching](https://overpass.ch/docs)
- [Overpass QL bounding-box and polygon filters](https://wiki.openstreetmap.org/wiki/Overpass_API/Overpass_QL)
- [H3 resolution statistics](https://h3geo.org/docs/core-library/restable/)
- [Laravel Cloud Object Storage](https://laravel.com/cloud/docs/resources/object-storage)
- [Laravel Cloud resources](https://laravel.com/cloud/app-resources)
- [Laravel 13 file storage](https://laravel.com/php/docs/13.x/filesystem)
- [OpenStreetMap copyright and attribution](https://www.openstreetmap.org/copyright)
- [OpenTrailPaper source and EBM map-tile overview](https://github.com/RaemondBW/OpenTrailPaper)
- [OpenTrailPaper setup and map-tile workflow](https://opentrailpaper.com/setup.html)
- [OpenStreetMap standard rendered-tile usage policy](https://operations.osmfoundation.org/policies/tiles/)
