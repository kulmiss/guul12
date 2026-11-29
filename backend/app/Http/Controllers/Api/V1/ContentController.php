<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\ContentChange;
use App\Models\TextbookReview;
use App\Models\Unit;
use App\Models\User;
use App\Services\ContentPayload;
use App\Services\PremiumService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Offline-first content delivery.
 *
 * - /catalog: subjects, units, chapter headers (small, free).
 * - /chapters/{id}: one chapter with everything to study it offline (free).
 * - /units/{id}/review: the unit's solved textbook review exercise (free).
 * - /units/{id}/review/pdf: its solved PDF, streamed (free, signed-in students only).
 * - /sync/changes: what changed since the app's last cursor, so it refreshes only those chapters.
 * - /sync/pack: a whole subject + grade at once (offline pack, Premium).
 */
class ContentController extends Controller
{
    private const CHANGES_PAGE = 500;

    public function __construct(private readonly ContentPayload $payload) {}

    public function catalog(): JsonResponse
    {
        return response()->json([
            'cursor' => ContentChange::latestCursor(),
            ...$this->payload->catalog(),
        ]);
    }

    public function chapter(Chapter $chapter): JsonResponse
    {
        abort_unless($chapter->is_active, 404);

        return response()->json([
            'cursor' => ContentChange::latestCursor(),
            ...$this->payload->chapter($chapter),
        ]);
    }

    /**
     * The solved review exercise at the end of a textbook unit (free, like chapters).
     */
    public function review(Unit $unit): JsonResponse
    {
        $review = TextbookReview::query()->where('unit_id', $unit->id)->first();
        abort_if(! $unit->is_active || $review === null, 404);

        return response()->json($this->payload->textbookReview($review));
    }

    /**
     * The solved PDF of the review exercise. Range requests are answered, so the app can stream it.
     */
    public function reviewPdf(Unit $unit): BinaryFileResponse
    {
        $review = TextbookReview::query()->where('unit_id', $unit->id)->first();
        $path = $review?->pdf_path;
        $disk = Storage::disk(TextbookReview::PDF_DISK);
        abort_if(! $unit->is_active || $path === null || $path === '' || ! $disk->exists($path), 404);

        // Not public: shared caches must never keep it (it needs a sign-in).
        return (new BinaryFileResponse($disk->path($path), 200, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ], public: false))
            ->setContentDisposition('inline', 'unit-'.$unit->number.'-review-solved.pdf')
            ->setPrivate()
            ->setMaxAge(86400);
    }

    public function changes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'since' => ['required', 'integer', 'min:0'],
        ]);

        $rows = ContentChange::query()
            ->where('id', '>', (int) $data['since'])
            ->orderBy('id')
            ->limit(self::CHANGES_PAGE + 1)
            ->get(['id', 'entity', 'chapter_id']);

        $hasMore = $rows->count() > self::CHANGES_PAGE;
        $rows = $rows->take(self::CHANGES_PAGE);

        $catalogChanged = $rows->contains(fn (ContentChange $c): bool => in_array($c->entity, ['subject', 'unit', 'chapter', 'textbook_review'], true));

        return response()->json([
            'cursor' => $rows->isEmpty() ? (int) $data['since'] : (int) $rows->max('id'),
            'has_more' => $hasMore,
            'catalog_changed' => $catalogChanged,
            'chapter_ids' => $rows->pluck('chapter_id')->filter()->unique()->sort()->values()->all(),
        ]);
    }

    public function pack(Request $request, PremiumService $premium): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $premium->isPremium($user)) {
            return response()->json(['code' => 'premium_required', 'message' => 'Premium'], 403);
        }

        $data = $request->validate([
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'grade' => ['required', 'integer', 'between:9,12'],
        ]);

        $chapters = Chapter::query()
            ->where('is_active', true)
            ->whereHas('unit', fn ($q) => $q->where('is_active', true)
                ->where('subject_id', $data['subject_id'])
                ->where('grade', $data['grade']))
            ->orderBy('sort')->orderBy('number')
            ->get();

        return response()->json([
            'cursor' => ContentChange::latestCursor(),
            'chapters' => $chapters->map(fn (Chapter $c): array => $this->payload->chapter($c))->values()->all(),
        ]);
    }
}
