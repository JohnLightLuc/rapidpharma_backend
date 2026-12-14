<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\WalletTransaction;
use App\Support\RechargeSettings;
use App\Support\SearchSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Solde et historique du porte-monnaie. */
class WalletController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $client = $request->user();
        $price = SearchSettings::price();
        $page = $client->walletTransactions()->latest('id')->simplePaginate(30);

        return response()->json([
            'data' => $page->getCollection()->map(fn (WalletTransaction $transaction) => [
                'id' => $transaction->id,
                'type' => $transaction->type,
                'label' => $transaction->label(),
                'amount' => $transaction->amount,
                'reference' => $transaction->reference,
                'created_at' => $transaction->created_at->toIso8601String(),
            ]),
            'wallet' => $client->wallet,
            'search_price' => $price,
            'searches_left' => $price > 0 ? intdiv($client->wallet, $price) : null,
            'recharge' => RechargeSettings::all(), // montants acceptés et opérateurs
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }
}
