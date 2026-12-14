<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\SubscriptionResource;
use App\Services\SubscriptionService;
use App\Support\Plans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions) {}

    /** Écran « Abonnement » : abonnement en cours, formules et historique. */
    public function index(Request $request): JsonResponse
    {
        $client = $request->user();
        $current = $client->activeSubscription();
        $plans = [];
        foreach (Plans::available() as $key => $plan) {
            $period = $this->subscriptions->period($client, $key);
            $plans[] = [
                'plan' => $key,
                ...$plan,
                'starts_at' => $period['starts_at']->toDateString(),
                'ends_at' => $period['ends_at']->toDateString(),
                'available_from' => $period['available_from']?->toDateString(),
            ];
        }

        return response()->json(['data' => [
            'current' => $current ? new SubscriptionResource($current) : null,
            'plans' => $plans,
            'history' => SubscriptionResource::collection($client->subscriptions()->with('payment')->latest('id')->limit(50)->get()),
            'wallet' => $client->wallet,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['plan' => ['required', 'string', Rule::in(array_keys(Plans::all()))], 'method' => ['required', 'in:wallet']]);

        return (new SubscriptionResource($this->subscriptions->subscribe($request->user(), $data['plan'])->load('payment')))->response()->setStatusCode(201);
    }
}
