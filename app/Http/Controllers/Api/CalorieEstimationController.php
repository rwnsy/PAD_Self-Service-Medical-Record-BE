<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EstimateCalorieRequest;
use App\Models\CalorieEstimation;
use App\Services\ActivityLogService;
use App\Services\Contracts\CalorieEstimationServiceInterface;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class CalorieEstimationController extends Controller
{
    public function __construct(
        private readonly CalorieEstimationServiceInterface $calorieEstimationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 15)));

        $records = $request->user()
            ->calorieEstimations()
            ->orderByDesc('recorded_at')
            ->orderByDesc('calorie_estimation_id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Riwayat estimasi kalori makanan berhasil diambil.',
            'data' => $records,
        ]);
    }

    public function estimate(EstimateCalorieRequest $request): JsonResponse
    {
        $result = $this->calorieEstimationService->estimate($request->file('image'));
        $imagePath = $result['image_path'] ?? null;
        unset($result['image_path']);

        $user = $request->user();

        if ($user !== null && Schema::hasTable('calorie_estimations')) {
            $foodNameInput = $request->input('food_name');
            $foodName = is_string($foodNameInput) && trim($foodNameInput) !== ''
                ? trim($foodNameInput)
                : (string) ($result['food_name'] ?? 'Ikan Salmon Panggang & Nasi');

            $notesInput = $request->input('notes');
            $notes = is_string($notesInput) && trim($notesInput) !== '' ? trim($notesInput) : null;

            $recordedAtInput = $request->input('recorded_at');
            $recordedAt = is_string($recordedAtInput) && trim($recordedAtInput) !== ''
                ? Carbon::parse($recordedAtInput, 'Asia/Jakarta')
                : now('Asia/Jakarta');

            $record = $user->calorieEstimations()->create([
                'food_name' => $foodName,
                'estimated_calories' => (int) ($result['estimated_calories'] ?? 533),
                'total_calories_min' => (int) ($result['total_calories_min'] ?? 470),
                'total_calories_max' => (int) ($result['total_calories_max'] ?? 595),
                'image_path' => $imagePath,
                'foods' => $result['foods'] ?? [],
                'notes' => $notes,
                'source' => 'dummy',
                'is_mock' => true,
                'recorded_at' => $recordedAt,
            ]);

            $result['calorie_estimation_id'] = $record->calorie_estimation_id;
            $result['food_name'] = $record->food_name;
            $result['notes'] = $record->notes;
            $result['recorded_at'] = $record->recorded_at?->toIso8601String();
        }

        return response()->json([
            'success' => true,
            'message' => 'Estimasi kalori makanan berhasil dihitung (data simulasi).',
            'data' => $result,
        ]);
    }

    public function show(Request $request, int $calorieEstimationId): JsonResponse
    {
        $record = $this->findOwnedRecord($request, $calorieEstimationId);

        if ($record === null) {
            return response()->json([
                'success' => false,
                'message' => 'Catatan estimasi kalori tidak ditemukan.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Detail estimasi kalori makanan berhasil diambil.',
            'data' => $record,
        ]);
    }

    public function update(Request $request, int $calorieEstimationId): JsonResponse
    {
        $record = $this->findOwnedRecord($request, $calorieEstimationId);

        if ($record === null) {
            return response()->json([
                'success' => false,
                'message' => 'Catatan estimasi kalori tidak ditemukan.',
                'data' => null,
            ], 404);
        }

        $validated = $request->validate([
            'food_name' => ['sometimes', 'required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'recorded_at' => ['sometimes', 'date', 'before_or_equal:now'],
        ]);

        if (isset($validated['recorded_at'])) {
            $validated['recorded_at'] = Carbon::parse($validated['recorded_at'], 'Asia/Jakarta');
        }

        $record->update($validated);

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($request->user()->user_id, 'CALORIE_RECORD_UPDATE', "Calorie record #{$calorieEstimationId} updated.");

        return response()->json([
            'success' => true,
            'message' => 'Catatan estimasi kalori berhasil diperbarui.',
            'data' => $record->fresh(),
        ]);
    }

    public function destroy(Request $request, int $calorieEstimationId): JsonResponse
    {
        $record = $this->findOwnedRecord($request, $calorieEstimationId);

        if ($record === null) {
            return response()->json([
                'success' => false,
                'message' => 'Catatan estimasi kalori tidak ditemukan.',
                'data' => null,
            ], 404);
        }

        $imagePath = $record->getRawOriginal('image_path');
        $record->delete();

        if (is_string($imagePath) && $imagePath !== '' && Storage::disk('local')->exists($imagePath)) {
            Storage::disk('local')->delete($imagePath);
        }

        /** @var ActivityLogService $activityLog */
        $activityLog = app(ActivityLogService::class);
        $activityLog->log($request->user()->user_id, 'CALORIE_RECORD_DELETE', "Calorie record #{$calorieEstimationId} deleted.");

        return response()->json([
            'success' => true,
            'message' => 'Catatan estimasi kalori berhasil dihapus.',
            'data' => null,
        ]);
    }

    /**
     * Menampilkan file foto makanan dari storage privat secara aman via signed URL.
     */
    public function showImage(Request $request, string $filename): mixed
    {
        // Cegah directory traversal
        $sanitizedFilename = basename($filename);

        if (! Storage::disk('local')->exists('calorie-estimates/'.$sanitizedFilename)) {
            abort(404, 'Foto makanan tidak ditemukan atau telah kedaluwarsa.');
        }

        return Storage::disk('local')->response('calorie-estimates/'.$sanitizedFilename, null, [
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function findOwnedRecord(Request $request, int $calorieEstimationId): ?CalorieEstimation
    {
        return $request->user()
            ->calorieEstimations()
            ->whereKey($calorieEstimationId)
            ->first();
    }
}
