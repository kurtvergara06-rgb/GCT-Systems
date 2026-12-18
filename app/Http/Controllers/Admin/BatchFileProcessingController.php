<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\BatchUpload;
use App\Models\Admin\GpsTripRecord;
use App\Models\Maintenance\Bus;
use App\Traits\SystemDataUpdateBroadcaster;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Jobs\ProcessGpsPdfBatch;
use App\Jobs\EnrichGpsNlpChunk;
use App\Services\Gps\PdfGpsRuleParser;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Facades\Auth;

class BatchFileProcessingController extends Controller
{
    use SystemDataUpdateBroadcaster;

    public function nlpStatus(): \Illuminate\Http\JsonResponse
    {
        $disabled = ! (bool) config('gps_nlp.enabled');
        if ($disabled) {
            return response()->json(['status' => 'disabled', 'message' => 'GPS NLP enrichment is disabled.'])
                ->header('Cache-Control', 'no-store');
        }

        if (! config('gps_nlp.token')) {
            return response()->json(['status' => 'offline', 'message' => 'NLP shared token is not configured.'])
                ->header('Cache-Control', 'no-store');
        }

        try {
            $ready = \Illuminate\Support\Facades\Cache::remember('gps-nlp-enrichment-readiness', 15, function (): bool {
                $url = rtrim((string) config('gps_nlp.url'), '/').'/nlp/enrich-gps-status';
                $response = \Illuminate\Support\Facades\Http::withHeaders([
                    'X-GCT-NLP-Token' => (string) config('gps_nlp.token'),
                ])->connectTimeout(2)->timeout(3)->get($url);

                return $response->successful()
                    && $response->json('ready') === true
                    && $response->json('source') === 'operational_rules';
            });

            return response()->json([
                'status' => $ready ? 'online' : 'offline',
                'message' => $ready
                    ? 'Lightweight rule-based GPS NLP is ready.'
                    : 'NLP service is unavailable or not ready.',
            ])->header('Cache-Control', 'no-store');
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('GPS NLP readiness request failed', [
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'status' => 'offline',
                'message' => 'NLP service cannot be reached.',
            ])->header('Cache-Control', 'no-store');
        }
    }

    public function index(Request $request)
    {
        $batches = BatchUpload::query()
            ->withCount('tripRecords')
            ->latest()
            ->get();

        $selectedBatchId = $request->integer('batch_id');

        if (! $selectedBatchId && $batches->isNotEmpty()) {
            $selectedBatchId = $batches->first()->id;
        }

        $selectedBatch = $selectedBatchId
            ? BatchUpload::withCount('tripRecords')->find($selectedBatchId)
            : null;

        // Preview validated extracted records in the main table immediately,
        // including In Review batches. Publication still requires confirmation.
        $recordsQuery = GpsTripRecord::query()->with('batchUpload');
        if ($selectedBatch && in_array($selectedBatch->status, ['In Review', 'Processed'], true)) {
            $recordsQuery->where('batch_upload_id', $selectedBatch->id);
        } else {
            $recordsQuery->whereRaw('1 = 0');
        }

        if ($request->filled('search')) {
            $search = trim($request->search);

            $recordsQuery->where(function ($query) use ($search) {
                $query->where('record_no', 'like', "%{$search}%")
                    ->orWhere('bus_no', 'like', "%{$search}%")
                    ->orWhere('grouping', 'like', "%{$search}%")
                    ->orWhere('trip_type', 'like', "%{$search}%")
                    ->orWhere('initial_location', 'like', "%{$search}%")
                    ->orWhere('final_location', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('coordinates', 'like', "%{$search}%");
            });
        }

        $nlpEnabled = (bool) config('gps_nlp.enabled')
            && \Illuminate\Support\Facades\Schema::hasTable('gps_nlp_enrichments');
        if ($nlpEnabled) {
            $recordsQuery->with('nlpEnrichment');
        }

        $records = $recordsQuery
            ->latest('beginning_at')
            ->paginate(50, ['*'], 'records_page')
            ->withQueryString();

        $selectedRecordId = $request->integer('selected_record');

        $selectedRecord = $selectedRecordId
            ? GpsTripRecord::with('batchUpload')->find($selectedRecordId)
            : ($selectedBatch?->tripRecords()->latest('beginning_at')->first());

        if (
            $selectedRecord &&
            $selectedBatchId &&
            $selectedRecord->batch_upload_id !== $selectedBatchId
        ) {
            $selectedRecord = $selectedBatch?->tripRecords()
                ->latest('beginning_at')
                ->first();
        }

        $allSelectedRecords = $selectedBatch
            ? $selectedBatch->tripRecords()
                ->orderBy('beginning_at')
                ->paginate(50, ['*'], 'preview_page')
                ->withQueryString()
            : new \Illuminate\Pagination\LengthAwarePaginator([], 0, 50);

        // Coverage uses only records belonging to the selected upload.
        // Aggregate in SQL to avoid loading thousands of GPS intervals.
        $fleetCoverage = $selectedBatch
            ? $selectedBatch->tripRecords()
                ->selectRaw('UPPER(TRIM(bus_no)) as vehicle, COUNT(*) as record_count')
                ->whereNotNull('bus_no')
                ->whereRaw("TRIM(bus_no) <> ''")
                ->groupByRaw('UPPER(TRIM(bus_no))')
                ->orderByDesc('record_count')
                ->get()
            : collect();

        $fleetVehicleCount = $fleetCoverage->count();
        $fleetRecordCount = $fleetCoverage->sum('record_count');

        $filesUploaded = BatchUpload::count();

        $processedBatches = BatchUpload::query()
            ->where('status', 'Processed')
            ->count();

        $inReviewBatches = BatchUpload::query()
            ->where('status', 'In Review')
            ->count();

        $recordsExtracted = GpsTripRecord::count();

        $nlpAnalyzedCount = $nlpEnabled && $selectedBatch
            ? DB::table('gps_nlp_enrichments')->where('batch_upload_id', $selectedBatch->id)->count()
            : 0;

        return view('Admin.Data_Management.batch-file-processing', compact(
            'batches',
            'records',
            'selectedRecord',
            'selectedBatchId',
            'selectedBatch',
            'allSelectedRecords',
            'filesUploaded',
            'processedBatches',
            'inReviewBatches',
            'recordsExtracted',
            'fleetCoverage',
            'fleetVehicleCount',
            'fleetRecordCount',
            'nlpEnabled',
            'nlpAnalyzedCount'
        ));
    }

    public function upload(Request $request)
    {
        $validated = $request->validate([
            'gps_file' => [
                'required',
                'file',
                'mimes:pdf,csv,json,txt,xls,xlsx',
                'max:51200',
            ],
            'module' => ['nullable', 'in:Operation'],
            'data_type' => ['nullable', 'in:GPS Trip Records'],
        ], [
            'gps_file.required' => 'Please select a GPS file to upload.',
            'gps_file.mimes' => 'Please upload a supported GPS file (PDF, CSV, JSON, TXT, XLS, or XLSX).',
            'gps_file.file' => 'Please upload a valid GPS file.',
            'module.in' => 'Only Operation module is supported for batch processing.',
            'data_type.in' => 'Only GPS Trip Records are supported for batch processing.',
        ]);

        $file = $validated['gps_file'];
        $extension = strtolower($file->getClientOriginalExtension());
        $mimeType = strtolower($file->getMimeType() ?? '');

        $allowedExtensions = ['pdf', 'csv', 'json', 'txt', 'xls', 'xlsx'];
        if (! in_array($extension, $allowedExtensions, true)) {
            return back()->withErrors([
                'gps_file' => 'Please upload a supported GPS file (PDF, CSV, JSON, TXT, XLS, or XLSX).',
            ]);
        }

        $validMime = match ($extension) {
            'pdf' => str_contains($mimeType, 'pdf') || $mimeType === 'application/octet-stream',
            'csv' => str_contains($mimeType, 'csv') || str_contains($mimeType, 'plain') || str_contains($mimeType, 'text') || $mimeType === 'application/octet-stream' || str_contains($mimeType, 'excel'),
            'txt' => str_contains($mimeType, 'plain') || str_contains($mimeType, 'text') || $mimeType === 'application/octet-stream',
            'json' => str_contains($mimeType, 'json') || str_contains($mimeType, 'plain') || str_contains($mimeType, 'text') || $mimeType === 'application/octet-stream',
            'xls', 'xlsx' => str_contains($mimeType, 'spreadsheet') || str_contains($mimeType, 'excel') || str_contains($mimeType, 'office') || str_contains($mimeType, 'zip') || $mimeType === 'application/octet-stream',
            default => false,
        };

        if (! $validMime) {
            return back()->withErrors([
                'gps_file' => 'The uploaded file format does not match a valid GPS trip record file.',
            ]);
        }

        if ($request->filled('module') && $request->input('module') !== 'Operation') {
            return back()->withErrors([
                'gps_file' => 'Only Operation — GPS Trip Records are supported.',
            ]);
        }

        if ($request->filled('data_type') && $request->input('data_type') !== 'GPS Trip Records') {
            return back()->withErrors([
                'gps_file' => 'Only Operation — GPS Trip Records are supported.',
            ]);
        }

        // Compare file contents, not filenames. Failed batches remain retryable.
        $incomingHash = hash_file('sha256', $file->getRealPath());
        $incomingSize = $file->getSize();
        foreach (BatchUpload::query()->whereIn('status', ['Processing', 'In Review', 'Processed'])->cursor() as $existingBatch) {
            if (! $existingBatch->file_path || ! Storage::disk('public')->exists($existingBatch->file_path)) {
                continue;
            }
            if (Storage::disk('public')->size($existingBatch->file_path) !== $incomingSize) {
                continue;
            }
            if (hash_file('sha256', Storage::disk('public')->path($existingBatch->file_path)) === $incomingHash) {
                return redirect()->to(route('batch-file-processing', [
                    'batch_id' => $existingBatch->id,
                ], false))->with('error', 'This exact GPS file was already uploaded as batch #'.$existingBatch->id.'. Open the existing batch instead.');
            }
        }

        $batch = null;
        $filePath = null;

        try {
            if (! $file->isValid()) {
                throw new \RuntimeException(
                    'The uploaded file is invalid or incomplete.'
                );
            }

            if (! Storage::disk('public')->exists('gps-batches')) {
                Storage::disk('public')->makeDirectory('gps-batches');
            }

            $storedName = now()->format('YmdHis')
                . '_'
                . Str::random(10)
                . '.'
                . $extension;

            $filePath = $file->storeAs(
                'gps-batches',
                $storedName,
                'public'
            );

            if (! $filePath) {
                throw new \RuntimeException(
                    'The uploaded file could not be saved on the server.'
                );
            }

            if (! Storage::disk('public')->exists($filePath)) {
                throw new \RuntimeException(
                    'The uploaded file was not found after saving.'
                );
            }

            $batch = BatchUpload::create([
                'file_name' => $file->getClientOriginalName(),
                'stored_name' => $storedName,
                'file_path' => $filePath,
                'file_type' => $extension,
                'module' => 'Operation',
                'data_type' => 'GPS Trip Records',
                'bus_no' => 'Multiple Buses',
                'uploaded_by' => Auth::id(),
                'status' => 'Processing',
                'total_records' => 0,
                'processed_records' => 0,
                'failed_records' => 0,
                'error_message' => null,
            ]);

            if ($extension === 'pdf') {
                ProcessGpsPdfBatch::dispatch($batch->id);
                return redirect()
                    ->to(route('batch-file-processing', ['batch_id' => $batch->id], false))
                    ->with('success', 'GPS PDF uploaded. Processing is queued; refresh this page to check its status.');
            }

            $result = match ($extension) {
                'pdf' => $this->processPdfFile($batch),
                'xls', 'xlsx' => $this->processExcelFile($batch),
                'json' => $this->processJsonFile($batch),
                default => $this->processCsvFile($batch),
            };

            $batch->update([
                'status' => 'In Review',
                'total_records' => $result['total'] ?? 0,
                'processed_records' => $result['processed'] ?? 0,
                'failed_records' => $result['failed'] ?? 0,
                'error_message' => ($result['failed'] ?? 0) > 0
                    ? (
                        $result['first_error']
                        ?? 'Some rows could not be processed. Please review the report data.'
                    )
                    : null,
            ]);

            EnrichGpsNlpChunk::enqueueIfEnabled($batch->id);

            $this->broadcastSystemDataUpdated(
                'Admin',
                'BatchUpload',
                'created',
                $batch->id,
                'A GPS batch file was uploaded and processed.'
            );

            $message = ($result['processed'] ?? 0)
                . ' valid record(s) saved';

            if (! empty($result['skipped_headers'])) {
                $message .= ', '
                    . $result['skipped_headers']
                    . ' header row(s) skipped';
            }

            if (! empty($result['skipped_no_bus_no'])) {
                $message .= ', '
                    . $result['skipped_no_bus_no']
                    . ' row(s) skipped (no Bus No.)';
            }

            if (($result['failed'] ?? 0) > 0) {
                $message .= ', '
                    . $result['failed']
                    . ' failed';
            }

            return redirect()
                ->to(route('batch-file-processing', [
                    'batch_id' => $batch->id,
                ], false))
                ->with('success', $message . '.');

        } catch (\Throwable $exception) {
            report($exception);

            $message = $exception instanceof \Illuminate\Database\QueryException
                ? 'The GPS import could not be processed due to a database error. Please contact the system administrator.'
                : 'The GPS import could not be processed. Please check the file or contact the system administrator.';

            if ($batch) {
                try {
                    $batch->update([
                        'status' => 'Failed',
                        'error_message' => $message,
                    ]);
                } catch (\Throwable $updateException) {
                    report($updateException);
                }
            } elseif ($filePath) {
                try {
                    Storage::disk('public')->delete($filePath);
                } catch (\Throwable $deleteException) {
                    report($deleteException);
                }
            }

            return redirect()
                ->to(route('batch-file-processing', [], false))
                ->with(
                    'error',
                    'Upload failed: ' . $message
                );
        }
    }

    public function updateRecord(
        Request $request,
        GpsTripRecord $gpsTripRecord
    ) {
        $gpsTripRecord->load('batchUpload');

        if ($gpsTripRecord->batchUpload?->status !== 'In Review') {
            return back()->with(
                'error',
                'Only records with In Review status can be edited.'
            );
        }

        $validated = $request->validate($this->recordValidationRules());

        $validated = $this->prepareRecordDates($validated);

        $gpsTripRecord->update($validated);

        $this->broadcastSystemDataUpdated(
            'Admin',
            'GpsTripRecord',
            'updated',
            $gpsTripRecord->id,
            'A GPS trip record was updated during review.'
        );

        return redirect()
        ->to(route('batch-file-processing', [
            'batch_id' => $gpsTripRecord->batch_upload_id,
            'selected_record' => $gpsTripRecord->id,
        ], false))
        ->with('success', 'GPS trip record updated successfully.');
    }

    public function bulkUpdateRecords(
        Request $request,
        BatchUpload $batchUpload
    ) {
        if ($batchUpload->status !== 'In Review') {
            return back()->with(
                'error',
                'Only records with In Review status can be edited.'
            );
        }

        $validated = $request->validate([
            'records' => ['required', 'array', 'min:1'],

            'records.*.id' => ['required', 'integer'],
            'records.*.bus_no' => ['required', 'string', 'max:100'],
            'records.*.record_no' => ['nullable', 'string', 'max:100'],
            'records.*.grouping' => ['nullable', 'string', 'max:255'],
            'records.*.trip_type' => ['nullable', 'string', 'max:100'],
            'records.*.beginning_at' => ['nullable', 'date'],
            'records.*.initial_location' => ['nullable', 'string', 'max:255'],
            'records.*.ending_at' => ['nullable', 'date'],
            'records.*.final_location' => ['nullable', 'string', 'max:255'],
            'records.*.duration_minutes' => ['nullable', 'numeric', 'min:0'],
            'records.*.total_minutes' => ['nullable', 'numeric', 'min:0'],
            'records.*.in_motion_minutes' => ['nullable', 'numeric', 'min:0'],
            'records.*.idling_minutes' => ['nullable', 'numeric', 'min:0'],
            'records.*.mileage_km' => ['nullable', 'numeric', 'min:0'],
            'records.*.engine_hours' => ['nullable', 'numeric', 'min:0'],
            'records.*.location' => ['nullable', 'string', 'max:255'],
            'records.*.coordinates' => ['nullable', 'string', 'max:255'],
            'records.*.description' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($validated, $batchUpload) {
            foreach ($validated['records'] as $recordData) {
                $recordId = $recordData['id'];

                $record = $batchUpload->tripRecords()
                    ->whereKey($recordId)
                    ->firstOrFail();

                unset($recordData['id']);

                $recordData = $this->prepareRecordDates($recordData);

                $record->update($recordData);
            }
        });

        $this->broadcastSystemDataUpdated(
            'Admin',
            'GpsTripRecord',
            'updated',
            $batchUpload->id,
            'GPS trip records were bulk updated during review.'
        );

        return redirect()
            ->to(route('batch-file-processing', [
                'batch_id' => $batchUpload->id,
            ], false))
            ->with(
                'success',
                'All edited GPS trip records were saved successfully.'
            );
    }

    public function confirm(BatchUpload $batchUpload)
    {
        abort_unless(auth()->user()?->hasSystemPermission('administration', 'full_control'), 403);
        if ($batchUpload->status === 'Failed') {
            return redirect()
                ->to(route('batch-file-processing', [], false))
                ->with(
                    'error',
                    'A failed upload cannot be marked as processed.'
                );
        }

        if ($batchUpload->status !== 'In Review') {
            return redirect()
                ->to(route('batch-file-processing', [
                    'batch_id' => $batchUpload->id,
                ], false))
                ->with(
                    'error',
                    'Only an In Review batch can be marked as Processed.'
                );
        }

        if ($batchUpload->tripRecords()->count() === 0) {
            return redirect()
                ->to(route('batch-file-processing', [
                    'batch_id' => $batchUpload->id,
                ], false))
                ->with(
                    'error',
                    'This batch has no valid trip records to process.'
                );
        }

        // A previously imported batch may have been uploaded before
        // duplicate protection existed. Block publication of overlapping data.
        foreach ($batchUpload->tripRecords()->cursor() as $record) {
            if ($this->hasGpsRecordConflict($record, $batchUpload->id, ['Processed'])) {
                return redirect()->to(route('batch-file-processing', [
                    'batch_id' => $batchUpload->id,
                ], false))->with('error', 'Cannot approve: GPS record '.$record->record_no.' overlaps a previously processed batch for bus '.$record->bus_no.'. Review the duplicate before approval.');
            }
        }

        $batchUpload->update([
            'status' => 'Processed',
        ]);

        $this->syncBusesFromProcessedBatch($batchUpload);

        $this->broadcastSystemDataUpdated(
            'Admin',
            'BatchUpload',
            'updated',
            $batchUpload->id,
            'A GPS batch upload was marked as Processed.'
        );

        return redirect()
            ->to(route('batch-file-processing', [
                'batch_id' => $batchUpload->id,
            ], false))
            ->with(
                'success',
                'Batch data was reviewed and marked as Processed.'
            );
    }

    public function destroy(BatchUpload $batchUpload)
    {
        abort_unless(auth()->user()?->hasSystemPermission('administration', 'full_control'), 403);
        $affectedBusNumbers = $batchUpload->tripRecords()
            ->whereNotNull('bus_no')
            ->pluck('bus_no')
            ->map(fn ($busNo) => strtoupper(trim($busNo)))
            ->filter()
            ->unique()
            ->values();

        Storage::disk('public')->delete($batchUpload->file_path);

        $batchId = $batchUpload->id;

        $batchUpload->delete();

        $this->refreshBusesLatestGps($affectedBusNumbers);

        $this->broadcastSystemDataUpdated(
            'Admin',
            'BatchUpload',
            'deleted',
            $batchId,
            'A GPS batch upload was deleted.'
        );

        return redirect()
            ->to(route('batch-file-processing', [], false))
            ->with(
                'success',
                'Uploaded file and all related trip records were deleted.'
            );
    }

    public function export(Request $request): StreamedResponse
    {
        $hasSelectedBatch = $request->filled('batch_id');
        $query = GpsTripRecord::query()
            ->whereHas('batchUpload', function ($query) use ($hasSelectedBatch) {
                $query->whereIn('status', $hasSelectedBatch
                    ? ['In Review', 'Processed']
                    : ['Processed']);
            });

        if ($request->filled('batch_id')) {
            $query->where('batch_upload_id', $request->batch_id);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);

            $query->where(function ($builder) use ($search) {
                $builder->where('record_no', 'like', "%{$search}%")
                    ->orWhere('bus_no', 'like', "%{$search}%")
                    ->orWhere('grouping', 'like', "%{$search}%")
                    ->orWhere('trip_type', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('coordinates', 'like', "%{$search}%");
            });
        }

        $fileName = 'gps-trip-records-'
            . now()->format('Y-m-d-His')
            . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'Record No.',
                'Bus No.',
                'Grouping',
                'Type',
                'Beginning',
                'Initial Location',
                'End',
                'Final Location',
                'Duration',
                'Total Time',
                'In Motion',
                'Idling',
                'Mileage',
                'Engine Hours',
                'Recorded Location',
                'Coordinates',
                'Remarks',
                'Source Format',
                'Severity',
            ]);

            $query
                ->orderByDesc('beginning_at')
                ->chunk(200, function ($records) use ($handle) {
                    foreach ($records as $record) {
                        fputcsv($handle, [
                            $record->record_no,
                            $record->bus_no,
                            $record->grouping,
                            $record->trip_type,
                            $record->beginning_at?->format('Y-m-d H:i:s'),
                            $record->initial_location,
                            $record->ending_at?->format('Y-m-d H:i:s'),
                            $record->final_location,
                            $record->duration_minutes,
                            $record->total_minutes,
                            $record->in_motion_minutes,
                            $record->idling_minutes,
                            $record->mileage_km,
                            $record->engine_hours,
                            $record->location,
                            $record->coordinates,
                            $record->description,
                            $record->source_format,
                            $record->severity,
                        ]);
                    }
                });

            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv',
        ]);
    }

    private function processCsvFile(BatchUpload $batch): array
    {
        $absolutePath = Storage::disk('public')->path($batch->file_path);

        $handle = fopen($absolutePath, 'r');

        if (! $handle) {
            throw new \RuntimeException(
                'Unable to read the uploaded GPS report.'
            );
        }

        $headers = fgetcsv($handle);
        $firstLine = fgets($handle);
        if ($firstLine === false || trim($firstLine) === '') {
            fclose($handle);

            throw new \RuntimeException(
                'The GPS report is empty or has no header row.'
            );
        }

        $candidates = [',', "\t", ';', '|'];
        $delimiter = ',';
        $maxCount = 0;
        foreach ($candidates as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $maxCount) {
                $maxCount = $count;
                $delimiter = $candidate;
            }
        }

        rewind($handle);
        $headers = fgetcsv($handle, 0, $delimiter);

        if (! $headers) {
            fclose($handle);

            throw new \RuntimeException(
                'The GPS report is empty or has no header row.'
            );
        }

        $headers = array_map(
            fn ($header) => $this->normalizeHeader($header),
            $headers
        );

        $total = 0;
        $processed = 0;
        $failed = 0;
        $firstFailureMessage = null;
        $seenSignatures = [];

        DB::transaction(function () use (
            $handle,
            $headers,
            $delimiter,
            $batch,
            &$total,
            &$processed,
            &$failed,
            &$firstFailureMessage,
            &$seenSignatures
        ) {
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $hasValues = count(array_filter(
                    $row,
                    fn ($value) => trim((string) $value) !== ''
                )) > 0;

                if (! $hasValues) {
                    continue;
                }

                $total++;

                try {
                    $row = array_pad($row, count($headers), null);

                    $data = array_combine(
                        $headers,
                        array_slice($row, 0, count($headers))
                    );

                    $normalizedData = [];

                    foreach ($data as $key => $value) {
                        $normalizedData[$key] = $this->cleanValue($value);
                    }

                    $payload = $this->mapUnifiedRecord(
                        $normalizedData,
                        'CSV'
                    );

                    $signature = $this->fingerprintRecord($payload);

                    if (in_array($signature, $seenSignatures, true)) {
                        throw new \RuntimeException(
                            'Duplicate row skipped during batch processing.'
                        );
                    }

                    $seenSignatures[] = $signature;

                    $this->saveRecord(
                        $batch,
                        $payload,
                        $normalizedData
                    );

                    $processed++;
                } catch (\Throwable $exception) {
                    $failed++;

                    if ($firstFailureMessage === null) {
                        $firstFailureMessage = $exception->getMessage();
                    }
                }
            }
        });

        fclose($handle);

        return [
            'total' => $total,
            'processed' => $processed,
            'failed' => $failed,
            'first_error' => $firstFailureMessage,
        ];
    }

    private function processJsonFile(BatchUpload $batch): array
    {
        $absolutePath = Storage::disk('public')->path($batch->file_path);

        if (! file_exists($absolutePath)) {
            throw new \RuntimeException(
                'Unable to read the uploaded GPS JSON report.'
            );
        }

        $content = file_get_contents($absolutePath);
        $decoded = json_decode($content, true);

        if (! is_array($decoded)) {
            throw new \RuntimeException(
                'The uploaded file is not a valid JSON document.'
            );
        }

        $records = $decoded;
        if (isset($decoded['records']) && is_array($decoded['records'])) {
            $records = $decoded['records'];
        } elseif (isset($decoded['data']) && is_array($decoded['data'])) {
            $records = $decoded['data'];
        } elseif (isset($decoded['trips']) && is_array($decoded['trips'])) {
            $records = $decoded['trips'];
        } elseif (isset($decoded['rows']) && is_array($decoded['rows'])) {
            $records = $decoded['rows'];
        }

        if (! empty($records) && ! isset($records[0]) && is_array($records)) {
            $records = [$records];
        }

        $total = 0;
        $processed = 0;
        $failed = 0;
        $firstFailureMessage = null;
        $seenSignatures = [];

        DB::transaction(function () use (
            $records,
            $batch,
            &$total,
            &$processed,
            &$failed,
            &$firstFailureMessage,
            &$seenSignatures
        ) {
            foreach ($records as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $total++;

                try {
                    $normalizedData = [];
                    foreach ($item as $key => $val) {
                        $cleanKey = $this->normalizeHeader((string) $key);
                        $normalizedData[$cleanKey] = is_array($val) ? json_encode($val) : $this->cleanValue($val);
                    }

                    $payload = $this->mapUnifiedRecord(
                        $normalizedData,
                        'JSON'
                    );

                    $signature = $this->fingerprintRecord($payload);

                    if (in_array($signature, $seenSignatures, true)) {
                        throw new \RuntimeException(
                            'Duplicate row skipped during JSON processing.'
                        );
                    }

                    $seenSignatures[] = $signature;

                    $this->saveRecord(
                        $batch,
                        $payload,
                        $item
                    );

                    $processed++;
                } catch (\Throwable $exception) {
                    $failed++;

                    if ($firstFailureMessage === null) {
                        $firstFailureMessage = $exception->getMessage();
                    }
                }
            }
        });

        return [
            'total' => $total,
            'processed' => $processed,
            'failed' => $failed,
            'first_error' => $firstFailureMessage,
        ];
    }

    private function processExcelFile(BatchUpload $batch): array
    {
        $absolutePath = Storage::disk('public')->path($batch->file_path);

        if (! file_exists($absolutePath)) {
            throw new \RuntimeException(
                'Unable to read the uploaded Excel file.'
            );
        }

        $spreadsheet = IOFactory::load($absolutePath);
        $worksheet = $spreadsheet->getActiveSheet();

        $rows = $worksheet->toArray(
            null,
            true,
            true,
            false
        );

        if (count($rows) < 2) {
            throw new \RuntimeException(
                'The Excel file is empty or has no data rows.'
            );
        }

        $headers = array_map(
            fn ($header) => $this->normalizeHeader((string) $header),
            $rows[0]
        );

        $total = 0;
        $processed = 0;
        $failed = 0;
        $firstFailureMessage = null;
        $seenSignatures = [];

        DB::transaction(function () use (
            $rows,
            $headers,
            $batch,
            &$total,
            &$processed,
            &$failed,
            &$firstFailureMessage,
            &$seenSignatures
        ) {
            foreach (array_slice($rows, 1) as $row) {
                $hasValues = count(array_filter(
                    $row,
                    fn ($value) => trim((string) $value) !== ''
                )) > 0;

                if (! $hasValues) {
                    continue;
                }

                $total++;

                try {
                    $row = array_pad($row, count($headers), null);

                    $data = array_combine(
                        $headers,
                        array_slice($row, 0, count($headers))
                    );

                    $normalizedData = [];

                    foreach ($data as $key => $value) {
                        if (
                            is_numeric($value) &&
                            $this->looksLikeExcelDateColumn($key)
                        ) {
                            try {
                                $value = ExcelDate::excelToDateTimeObject(
                                    $value
                                )->format('Y-m-d H:i:s');
                            } catch (\Throwable) {
                                // Keep original value.
                            }
                        }

                        $normalizedData[$key] = $this->cleanValue($value);
                    }

                    $payload = $this->mapUnifiedRecord(
                        $normalizedData,
                        'Excel'
                    );

                    $signature = $this->fingerprintRecord($payload);

                    if (in_array($signature, $seenSignatures, true)) {
                        throw new \RuntimeException(
                            'Duplicate row skipped during Excel processing.'
                        );
                    }

                    $seenSignatures[] = $signature;

                    $this->saveRecord(
                        $batch,
                        $payload,
                        $normalizedData
                    );

                    $processed++;
                } catch (\Throwable $exception) {
                    $failed++;

                    if ($firstFailureMessage === null) {
                        $firstFailureMessage = $exception->getMessage();
                    }
                }
            }
        });

        return [
            'total' => $total,
            'processed' => $processed,
            'failed' => $failed,
            'first_error' => $firstFailureMessage,
        ];
    }

    private function looksLikeExcelDateColumn(string $header): bool
    {
        $header = $this->normalizeHeader($header);

        return in_array($header, [
            'beginning',
            'beginning at',
            'start',
            'start time',
            'start date',
            'departure',
            'end',
            'ending',
            'end time',
            'end date',
            'arrival',
        ], true);
    }

    public function processPdfFile(BatchUpload $batch): array
    {
        // Local deterministic parsing. This path does not call FastAPI, NLP,
        // ML inference, or any externally hosted service.
        $lastProgress = -1;
        $payload = app(PdfGpsRuleParser::class)->extract(
            $batch->file_path,
            function (int $progress) use ($batch, &$lastProgress): void {
                if ($progress > $lastProgress) {
                    $batch->update(['progress_percentage' => $progress]);
                    $lastProgress = $progress;
                }
            }
        );
        $records = $payload['records'];

        $total = count($records);
        $processed = 0;
        $failed = 0;
        $skippedNoBusNo = 0;
        $firstFailureMessage = null;
        $seenSignatures = [];

        DB::transaction(function () use (
            $batch,
            $records,
            &$processed,
            &$failed,
            &$skippedNoBusNo,
            &$firstFailureMessage,
            &$seenSignatures
        ) {
            foreach ($records as $item) {
                try {
                    $busNo = $item['bus_no'] ?? null;

                    if (! $busNo || trim($busNo) === '') {
                        $skippedNoBusNo++;
                        continue;
                    }

                    $beginningAt = ! empty($item['beginning'])
                        ? $this->parseDateTime($item['beginning'])
                        : null;

                    $endingAt = ! empty($item['ending'])
                        ? $this->parseDateTime($item['ending'])
                        : null;

                    $recordPayload = [
                        'record_no' => $item['record_no'] ?? null,
                        'bus_no' => $busNo,
                        'grouping' => $item['grouping'] ?? null,
                        'trip_type' => $item['trip_type'] ?? null,
                        'beginning_at' => $beginningAt,
                        'initial_location' => $item['initial_location'] ?? null,
                        'ending_at' => $endingAt,
                        'final_location' => $item['final_location'] ?? null,
                        'duration_minutes' => $this->durationToMinutes(
                            isset($item['duration_minutes'])
                                ? (string) $item['duration_minutes']
                                : null
                        ),
                        'total_minutes' => $this->durationToMinutes(
                            isset($item['total_minutes'])
                                ? (string) $item['total_minutes']
                                : null
                        ),
                        'in_motion_minutes' => $this->durationToMinutes(
                            isset($item['in_motion_minutes'])
                                ? (string) $item['in_motion_minutes']
                                : null
                        ),
                        'idling_minutes' => $this->durationToMinutes(
                            isset($item['idling_minutes'])
                                ? (string) $item['idling_minutes']
                                : null
                        ),
                        'mileage_km' => isset($item['mileage_km']) && $item['mileage_km'] !== ''
                            ? (float) $item['mileage_km']
                            : null,
                        'engine_hours' => isset($item['engine_hours']) && $item['engine_hours'] !== ''
                            ? (float) $item['engine_hours']
                            : null,
                        'location' => $item['location'] ?? null,
                        'coordinates' => $item['coordinates'] ?? null,
                        'description' => $item['description'] ?? null,
                        'source_format' => 'GPS Engine Hours Report',
                        'severity' => 'Normal',
                    ];

                    $signature = $this->fingerprintRecord($recordPayload);

                    if (in_array($signature, $seenSignatures, true)) {
                        throw new \RuntimeException(
                            'Duplicate PDF record skipped during batch processing.'
                        );
                    }

                    $seenSignatures[] = $signature;

                    $rawData = $item['raw_data'] ?? $item;

                    if (! is_array($rawData)) {
                        $rawData = ['raw_value' => $rawData];
                    }

                    $this->saveRecord(
                        $batch,
                        $recordPayload,
                        $rawData
                    );

                    $processed++;
                } catch (\Throwable $exception) {
                    $failed++;

                    if ($firstFailureMessage === null) {
                        $firstFailureMessage = $exception->getMessage();
                    }
                }
            }
        });

        return [
            'total' => $total + ($payload['skipped_invalid'] ?? 0),
            'processed' => $processed,
            'failed' => $failed + ($payload['skipped_invalid'] ?? 0),
            'skipped_headers' => 0,
            'skipped_no_bus_no' => $skippedNoBusNo,
            'first_error' => $firstFailureMessage
                ?? (($payload['skipped_invalid'] ?? 0) > 0
                    ? $payload['skipped_invalid'].' PDF rows require review and were not imported.'
                    : null),
        ];
    }

    private function hasGpsRecordConflict(GpsTripRecord $record, int $excludeBatchId, array $statuses): bool
    {
        if (! $record->bus_no || ! $record->beginning_at || ! $record->ending_at) {
            return false;
        }

        return GpsTripRecord::query()
            ->where('batch_upload_id', '!=', $excludeBatchId)
            ->whereRaw('UPPER(TRIM(bus_no)) = ?', [strtoupper(trim($record->bus_no))])
            ->where('beginning_at', $record->beginning_at)
            ->where('ending_at', $record->ending_at)
            ->whereHas('batchUpload', fn ($query) => $query->whereIn('status', $statuses))
            ->exists();
    }

    private function saveRecord(
        BatchUpload $batch,
        array $payload,
        array $rawData
    ): void {
        // Prevent importing the same bus activity interval from another file.
        if (! empty($payload['bus_no']) && ! empty($payload['beginning_at']) && ! empty($payload['ending_at'])) {
            $candidate = new GpsTripRecord([
                'bus_no' => $payload['bus_no'],
                'beginning_at' => $payload['beginning_at'],
                'ending_at' => $payload['ending_at'],
            ]);
            if ($this->hasGpsRecordConflict($candidate, $batch->id, ['Processing', 'In Review', 'Processed'])) {
                throw new \RuntimeException('Duplicate GPS activity interval already exists in another batch for '.$payload['bus_no'].'.');
            }
        }

        $duration = $payload['duration_minutes'] ?? null;
        $total    = $payload['total_minutes'] ?? null;

        $record = GpsTripRecord::create([
            'batch_upload_id' => $batch->id,
            'record_no' => $payload['record_no'] ?? null,
            'bus_no' => $payload['bus_no'] ?? null,
            'grouping' => $payload['grouping'] ?? null,
            'trip_type' => $payload['trip_type'] ?? null,
            'beginning_at' => $payload['beginning_at'] ?? null,
            'initial_location' => $payload['initial_location'] ?? null,
            'ending_at' => $payload['ending_at'] ?? null,
            'final_location' => $payload['final_location'] ?? null,
            'duration_minutes' => $duration,
            'total_minutes' => $total,
            'in_motion_minutes' => $payload['in_motion_minutes'] ?? null,
            'idling_minutes' => $payload['idling_minutes'] ?? null,
            'mileage_km' => $payload['mileage_km'] ?? null,
            'engine_hours' => $payload['engine_hours'] ?? null,
            'location' => $payload['location'] ?? null,
            'coordinates' => $payload['coordinates'] ?? null,
            'description' => $payload['description'] ?? null,
            'source_format' => $payload['source_format'] ?? 'GPS Report',
            'severity' => $payload['severity'] ?? 'Normal',
            'raw_data' => array_merge(
                $rawData,
                [
                    'source_format' => $payload['source_format']
                        ?? 'GPS Report',
                ]
            ),
        ]);

        if (
            $record
            && $duration !== null
            && $total !== null
            && (int) $duration > 720
            && (int) $total > 720
        ) {
            $raw = $record->raw_data ?? [];
            $raw['activity_period_warning'] = 'Record duration exceeds 12 hours. '
                . 'This may represent a full vehicle activity period rather than '
                . 'a single trip. Requires Operations review.';
            $record->raw_data = $raw;
            $record->save();
        }
    }

    private function mapUnifiedRecord(
        array $data,
        string $sourceFormat
    ): array {
        $beginning = $this->parseDateTime(
            $this->valueFromRow(
                $data,
                [
                    'beginning',
                    'beginning at',
                    'start time',
                    'start',
                    'departure',
                    'start date',
                ]
            )
        );

        $ending = $this->parseDateTime(
            $this->valueFromRow(
                $data,
                [
                    'end',
                    'ending',
                    'end time',
                    'arrival',
                    'end date',
                ]
            )
        );

        $durationMinutes = $this->durationToMinutes(
            $this->valueFromRow(
                $data,
                [
                    'duration',
                    'duration minutes',
                    'trip duration',
                ]
            )
        );

        $totalMinutes = $this->durationToMinutes(
            $this->valueFromRow(
                $data,
                [
                    'total time',
                    'total minutes',
                    'total mins',
                    'total duration',
                ]
            )
        );

        $inMotionMinutes = $this->durationToMinutes(
            $this->valueFromRow(
                $data,
                [
                    'move time',
                    'moving time',
                    'in motion',
                    'in motion minutes',
                    'moving mins',
                    'moving minutes',
                ]
            )
        );

        $idlingMinutes = $this->durationToMinutes(
            $this->valueFromRow(
                $data,
                [
                    'idling',
                    'idle',
                    'idle time',
                    'idle duration',
                    'idle mins',
                    'idle minutes',
                ]
            )
        );

        $busNo = $this->valueFromRow(
            $data,
            [
                'bus no',
                'bus number',
                'bus',
                'vehicle id',
                'vehicle',
                'vehicle number',
                'vehicle no',
                'unit no',
                'unit number',
                'unit',
                'fleet no',
                'fleet number',
            ]
        );

        $recordNo = $this->valueFromRow(
            $data,
            [
                'record no',
                'record number',
                'no',
                'record',
            ]
        );

        return [
            'record_no' => $this->cleanValue($recordNo),
            'bus_no' => $this->cleanValue($busNo),
            'grouping' => $this->cleanValue(
                $this->valueFromRow(
                    $data,
                    [
                        'grouping',
                        'groupings',
                        'group',
                        'route',
                        'route name',
                    ]
                )
            ),
            'trip_type' => $this->cleanValue(
                $this->valueFromRow(
                    $data,
                    [
                        'type',
                        'trip type',
                        'trip',
                    ]
                )
            ),
            'beginning_at' => $beginning,
            'initial_location' => $this->cleanValue(
                $this->valueFromRow(
                    $data,
                    [
                        'initial location',
                        'origin',
                        'from',
                        'start location',
                    ]
                )
            ),
            'ending_at' => $ending,
            'final_location' => $this->cleanValue(
                $this->valueFromRow(
                    $data,
                    [
                        'final location',
                        'destination',
                        'to',
                        'end location',
                    ]
                )
            ),
            'duration_minutes' => $durationMinutes,
            'total_minutes' => $totalMinutes ?? $durationMinutes,
            'in_motion_minutes' => $inMotionMinutes,
            'idling_minutes' => $idlingMinutes,
            'mileage_km' => $this->numericValue(
                $this->valueFromRow(
                    $data,
                    [
                        'mileage',
                        'mileage km',
                        'mileage in trips',
                        'distance',
                        'km',
                    ]
                )
            ),
            'engine_hours' => $this->numericValue(
                $this->valueFromRow(
                    $data,
                    [
                        'engine hours',
                        'engine hour',
                        'hrs',
                    ]
                )
            ),
            'location' => $this->cleanValue(
                $this->valueFromRow(
                    $data,
                    [
                        'location',
                        'location name',
                        'site',
                    ]
                )
            ),
            'coordinates' => $this->cleanValue(
                $this->valueFromRow(
                    $data,
                    [
                        'coordinates',
                        'coordinate',
                        'lat lng',
                        'gps coordinates',
                        'gps',
                    ]
                )
            ),
            'description' => $this->cleanValue(
                $this->valueFromRow(
                    $data,
                    [
                        'description',
                        'remarks',
                        'comments',
                        'comment',
                        'notes',
                    ]
                )
            ),
            'source_format' => $sourceFormat,
            'severity' => $this->severityFromIdleMinutes($idlingMinutes),
        ];
    }

    private function recordValidationRules(): array
    {
        return [
            'bus_no' => ['required', 'string', 'max:100'],
            'record_no' => ['nullable', 'string', 'max:100'],
            'grouping' => ['nullable', 'string', 'max:255'],
            'trip_type' => ['nullable', 'string', 'max:100'],
            'beginning_at' => ['nullable', 'date'],
            'initial_location' => ['nullable', 'string', 'max:255'],
            'ending_at' => ['nullable', 'date'],
            'final_location' => ['nullable', 'string', 'max:255'],
            'duration_minutes' => ['nullable', 'numeric', 'min:0'],
            'total_minutes' => ['nullable', 'numeric', 'min:0'],
            'in_motion_minutes' => ['nullable', 'numeric', 'min:0'],
            'idling_minutes' => ['nullable', 'numeric', 'min:0'],
            'mileage_km' => ['nullable', 'numeric', 'min:0'],
            'engine_hours' => ['nullable', 'numeric', 'min:0'],
            'location' => ['nullable', 'string', 'max:255'],
            'coordinates' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function prepareRecordDates(array $data): array
    {
        $data['beginning_at'] = ! empty($data['beginning_at'])
            ? Carbon::parse($data['beginning_at'])
            : null;

        $data['ending_at'] = ! empty($data['ending_at'])
            ? Carbon::parse($data['ending_at'])
            : null;

        return $data;
    }

    private function normalizeHeader(?string $header): string
    {
        $header = preg_replace(
            '/^\xEF\xBB\xBF/',
            '',
            (string) $header
        );

        $header = mb_strtolower(trim($header), 'UTF-8');

        $header = preg_replace(
            '/[^\p{L}\p{N}]+/u',
            ' ',
            $header
        );

        return trim(preg_replace('/\s+/', ' ', $header));
    }

    private function cleanValue($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function valueFromRow(
        array $data,
        array $possibleHeaders
    ): ?string {
        foreach ($possibleHeaders as $header) {
            $header = $this->normalizeHeader($header);

            if (array_key_exists($header, $data)) {
                return $data[$header];
            }
        }

        return null;
    }

    private function fingerprintRecord(array $payload): string
    {
        $beginning = $payload['beginning_at'] ?? null;
        $ending = $payload['ending_at'] ?? null;

        $values = [
            $payload['record_no'] ?? null,
            $payload['bus_no'] ?? null,
            $payload['grouping'] ?? null,
            $payload['trip_type'] ?? null,
            $beginning instanceof Carbon
                ? $beginning->toDateTimeString()
                : $beginning,
            $payload['initial_location'] ?? null,
            $ending instanceof Carbon
                ? $ending->toDateTimeString()
                : $ending,
            $payload['final_location'] ?? null,
            $payload['duration_minutes'] ?? null,
            $payload['location'] ?? null,
            $payload['coordinates'] ?? null,
            $payload['description'] ?? null,
        ];

        return md5(
            implode(
                '|',
                array_map(
                    fn ($value) => (string) ($value ?? ''),
                    $values
                )
            )
        );
    }

    private function numericValue(?string $value): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $cleanValue = preg_replace(
            '/[^0-9.\-]/',
            '',
            str_replace(',', '', $value)
        );

        return is_numeric($cleanValue)
            ? (float) $cleanValue
            : null;
    }

    private function durationToMinutes(?string $value): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = strtolower(trim($value));

        // '07:07:36' / '07:07' clock format: seconds kept as a fraction so
        // '07:07:36' -> 427.6 and '14:00:57' -> 840.95 (not 428 / 841).
        if (
            preg_match(
                '/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/',
                $value,
                $matches
            )
        ) {
            $hours = (int) $matches[1];
            $minutes = (int) $matches[2];
            $seconds = isset($matches[3])
                ? (int) $matches[3]
                : 0;

            return ($hours * 60)
                + $minutes
                + ($seconds / 60);
        }

        // Explicit decimal hours ('8.5 hours', '1 hr', '2 h') -> minutes.
        $hours = null;
        if (preg_match('/(\d+(?:\.\d+)?)\s*(h|hr|hrs|hour|hours)/', $value, $hourMatches)) {
            $hours = (float) $hourMatches[1];
        }

        // Explicit minutes ('45 mins', '1 min', '30 m').
        $minutes = null;
        if (preg_match('/(\d+(?:\.\d+)?)\s*(m|min|mins|minute|minutes)/', $value, $minuteMatches)) {
            $minutes = (float) $minuteMatches[1];
        }

        if ($hours !== null || $minutes !== null) {
            return (($hours ?? 0) * 60) + ($minutes ?? 0);
        }

        // Bare numeric value -> minutes as-is.
        $numeric = $this->numericValue($value);

        return $numeric !== null
            ? round($numeric, 4)
            : null;
    }

    private function parseDateTime(?string $value): ?Carbon
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function severityFromIdleMinutes(?int $idleMinutes): string
    {
        if ($idleMinutes === null) {
            return 'Normal';
        }

        return match (true) {
            $idleMinutes >= 30 => 'High',
            $idleMinutes >= 20 => 'Medium',
            $idleMinutes >= 10 => 'Low',
            default => 'Normal',
        };
    }


    /*
    |--------------------------------------------------------------------------
    | Bus Master List GPS Synchronization
    |--------------------------------------------------------------------------
    */
    private function syncBusesFromProcessedBatch(BatchUpload $batchUpload): void
    {
        $busNumbers = $batchUpload->tripRecords()
            ->whereNotNull('bus_no')
            ->pluck('bus_no')
            ->map(fn ($busNo) => strtoupper(trim((string) $busNo)))
            ->filter()
            ->unique()
            ->values();

        $this->refreshBusesLatestGps($busNumbers);
    }

    private function refreshBusesLatestGps($busNumbers): void
    {
        foreach ($busNumbers as $busNo) {
            $normalizedBusNo = strtoupper(trim((string) $busNo));

            $bus = Bus::query()
                ->whereRaw(
                    'UPPER(TRIM(bus_no)) = ?',
                    [$normalizedBusNo]
                )
                ->first();

            /*
            |------------------------------------------------------------------
            | Do not create buses automatically from GPS records.
            | Operation owns the official Bus Master List.
            |------------------------------------------------------------------
            */
            if (! $bus) {
                continue;
            }

            /*
            |------------------------------------------------------------------
            | Get the latest processed GPS record for this bus.
            |
            | This record supplies:
            | - Latest GPS mileage
            | - Route / grouping
            |------------------------------------------------------------------
            */
            $latestRecord = GpsTripRecord::query()
                ->whereRaw(
                    'UPPER(TRIM(bus_no)) = ?',
                    [$normalizedBusNo]
                )
                ->whereHas('batchUpload', function ($query) {
                    $query->where('status', 'Processed');
                })
                ->orderByDesc('beginning_at')
                ->orderByDesc('id')
                ->first();

            /*
            |------------------------------------------------------------------
            | No remaining processed GPS data exists for this bus.
            | Keep manually maintained model and route information unchanged.
            |------------------------------------------------------------------
            */
            if (! $latestRecord) {
                $bus->update([
                    'latest_gps_km' => null,
                    'latest_gps_at' => null,
                ]);

                continue;
            }

            $updates = [
                'latest_gps_at' => $latestRecord->beginning_at
                    ?? $latestRecord->created_at,
            ];

            // Engine Hours PDF grouping is a timestamp and mileage is the
            // distance of one activity interval, not an odometer reading.
            // Neither value belongs in the Bus Master route/odometer fields.
            $isEngineActivity = $latestRecord->source_format === 'GPS Engine Hours Report'
                || $latestRecord->trip_type === 'Engine Activity';
            if (! $isEngineActivity) {
                $updates['latest_gps_km'] = $latestRecord->mileage_km;
            }

            /*
            |------------------------------------------------------------------
            | Copy the cleaned GPS grouping into the Bus Master List route.
            | Never replace an existing route with an empty GPS value.
            |------------------------------------------------------------------
            */
            if (
                ! $isEngineActivity &&
                $latestRecord->grouping !== null &&
                trim((string) $latestRecord->grouping) !== ''
            ) {
                $updates['route_grouping'] = trim(
                    (string) $latestRecord->grouping
                );
            }

            $bus->update($updates);
        }
    }

}
