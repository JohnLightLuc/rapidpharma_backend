<?php

namespace App\Http\Controllers\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use App\Models\Review;
use App\Notifications\NotificationType;
use App\Services\ReservationService;
use App\Services\SearchService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Un avis par recherche, une fois la recherche et sa réservation terminées. */
class ReviewController extends Controller
{
    public function __invoke(Request $request, string $ref, SearchService $searches, ReservationService $reservations): JsonResponse
    {
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'tags' => ['nullable', 'array', 'list'],
            'tags.*' => ['distinct', Rule::in(Review::TAGS)],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $search = $request->user()->searches()->where('ref', $ref)->firstOrFail();
        $searches->close($search);
        $reservations->expireOverdue($search->reservations()->getQuery());

        $reservation = $search->reservations()->latest('id')->first();
        if (! $search->ended_at || $reservation?->isActive()) {
            throw new ApiException(409, 'review_too_early', 'Vous pourrez donner votre avis une fois la recherche ou le retrait terminé.');
        }

        try {
            $review = $search->review()->create($data + ['client_id' => $search->client_id, 'reservation_id' => $reservation?->id, 'pharmacy_id' => $reservation?->pharmacy_id])->refresh();
        } catch (UniqueConstraintViolationException) {
            throw new ApiException(409, 'already_reviewed', 'Vous avez déjà donné votre avis.');
        }

        if ($reservation?->status === 'picked') {
            $reservation->pharmacy->informTeam('retrait', NotificationType::ReviewNew, 'Nouvel avis patient',
                str_repeat('★', $review->rating).str_repeat('☆', 5 - $review->rating).($review->comment ? ' « '.Str::limit($review->comment, 80).' »' : ''),
                ['reservation' => $reservation->id, 'rating' => $review->rating]);
        }

        return (new ReviewResource($review))->response()->setStatusCode(201);
    }
}
