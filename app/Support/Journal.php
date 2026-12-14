<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\SearchResponse;

/** Lignes de détail du journal de l'officine (« Cystinol × 1 · 6 200 FCFA · en 48 s »). */
class Journal
{
    public const ANSWERS = ['all' => 'Tout disponible', 'partial' => 'En partie', 'none' => 'Indisponible'];

    public const PAYMENTS = ['especes' => 'en espèces', 'orange_money' => 'par Orange Money', 'wave' => 'par Wave', 'mtn_momo' => 'par MTN MoMo', 'assurance_complement' => 'en complément d\'assurance'];

    public static function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' FCFA';
    }

    /** « 48 s », « 1 min 12 ». */
    public static function duration(int $seconds): string
    {
        return $seconds < 60 ? "{$seconds} s" : intdiv($seconds, 60).' min '.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /** @param  list<array{n: string, q: int|string}>  $lines */
    public static function products(array $lines, int $max = 2): string
    {
        $names = array_map(fn (array $line) => $line['n'].(is_numeric($line['q'] ?? null) ? ' × '.$line['q'] : ''), array_slice($lines, 0, $max));
        $more = count($lines) - $max;

        return implode(', ', $names).($more > 0 ? " + {$more}" : '');
    }

    public static function answer(Search $search, SearchResponse $response): string
    {
        $parts = ['Requête '.$search->code->code];
        $available = array_values(array_filter($response->lines, fn (array $line) => $line['available']));
        if ($available) {
            $parts[] = self::products($available);
            $parts[] = self::fcfa($response->total);
        }
        $equivalents = array_filter(array_map(fn (array $line) => $line['equivalent'] ?? null, $response->lines));
        if ($equivalents) {
            $parts[] = 'équivalent '.implode(', ', $equivalents);
        }
        $parts[] = 'en '.self::duration($response->answer_seconds);

        return implode(' · ', $parts);
    }

    public static function reservation(Reservation $reservation): string
    {
        return implode(' · ', [$reservation->pickup_code, self::products($reservation->items()), 'frais '.self::fcfa($reservation->fee)]);
    }

    public static function conversation(Conversation $conversation): string
    {
        return implode(' · ', array_filter([$conversation->topic, $conversation->product, $conversation->client?->maskedPhone()]));
    }
}
