import { readFileSync } from 'node:fs';
import { cellToBoundary, cellToLatLng, gridDisk, latLngToCell } from 'h3-js';

const request = JSON.parse(readFileSync(0, 'utf8'));

function result() {
    switch (request.action) {
        case 'cell':
            return latLngToCell(request.latitude, request.longitude, request.resolution);
        case 'disks':
            return Object.fromEntries(request.cells.map((cell) => [cell, gridDisk(cell, 1)]));
        case 'centers':
            return Object.fromEntries(request.cells.map((cell) => [cell, cellToLatLng(cell)]));
        case 'boundaries':
            return Object.fromEntries(request.cells.map((cell) => [cell, cellToBoundary(cell)]));
        default:
            throw new Error(`Unknown H3 bridge action: ${request.action}`);
    }
}

try {
    process.stdout.write(JSON.stringify(result()));
} catch (error) {
    process.stderr.write(`${error.message}\n`);
    process.exitCode = 1;
}
