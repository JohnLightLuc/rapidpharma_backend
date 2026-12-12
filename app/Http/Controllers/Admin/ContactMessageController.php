<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Messages du site (module `tickets`) : les administrateurs du support les traitent. */
class ContactMessageController extends Controller
{
    /** Sans `status`, les messages non traités ; les plus anciens d'abord, pour répondre dans l'ordre. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(ContactMessage::STATUSES))],
            'profile' => ['nullable', Rule::in(array_keys(ContactMessage::PROFILES))],
            'mine' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $messages = ContactMessage::with('assignee')
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status), fn ($query) => $query->where('status', '!=', 'done'))
            ->when($data['profile'] ?? null, fn ($query, $profile) => $query->where('profile', $profile))
            ->when($request->boolean('mine'), fn ($query) => $query->where('assigned_to', $request->user()->id))
            ->when($data['q'] ?? null, fn ($query, $q) => $query->whereAny(['ref', 'name', 'contact', 'message'], 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->when(($data['status'] ?? null) === 'done', fn ($query) => $query->latest('handled_at'), fn ($query) => $query->oldest())
            ->paginate(30)->withQueryString();

        return response()->json([
            'data' => $messages->getCollection()->map(fn (ContactMessage $message) => $this->summary($message)),
            'meta' => ['current_page' => $messages->currentPage(), 'last_page' => $messages->lastPage(), 'total' => $messages->total()],
            'counts' => [
                'new' => ContactMessage::where('status', 'new')->count(),
                'in_progress' => ContactMessage::where('status', 'in_progress')->count(),
                'unassigned' => ContactMessage::whereNull('assigned_to')->where('status', '!=', 'done')->count(),
            ],
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json(['data' => [
            'statuses' => ContactMessage::STATUSES,
            'profiles' => ContactMessage::PROFILES,
            'assignees' => Admin::where('status', 'active')->orderBy('name')->get()->filter(fn (Admin $admin) => $admin->canWrite('tickets'))->map->only('id', 'name')->values(),
        ]]);
    }

    public function show(ContactMessage $message): JsonResponse
    {
        return response()->json(['data' => $this->summary($message->load('assignee')) + ['message' => $message->message, 'note' => $message->note]]);
    }

    /** Statut, administrateur chargé du message, note interne. Un message pris en charge passe « en cours ». */
    public function update(Request $request, ContactMessage $message): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'required', Rule::in(array_keys(ContactMessage::STATUSES))],
            'assigned_to' => ['sometimes', 'nullable', 'integer', Rule::exists('admins', 'id')->where('status', 'active')],
            'note' => ['sometimes', 'nullable', 'string', 'max:3000'],
        ]);
        $before = $message->only('status', 'assigned_to', 'note');

        if (($data['assigned_to'] ?? null) && $message->status === 'new' && ! isset($data['status'])) {
            $data['status'] = 'in_progress';
        }
        if (isset($data['status'])) {
            $data['handled_at'] = $data['status'] === 'done' ? ($message->handled_at ?? now()) : null;
        }
        $message->update($data);

        $changed = array_diff_assoc(array_map('strval', $message->only(array_keys($before))), array_map('strval', $before));
        if ($changed) {
            $request->user()->audit('Message du site modifié', $message->ref, ['before' => array_intersect_key($before, $changed), 'after' => array_intersect_key($message->only(array_keys($before)), $changed)]);
        }

        return $this->show($message);
    }

    public function take(Request $request, ContactMessage $message): JsonResponse
    {
        return $this->update($request->merge(['assigned_to' => $request->user()->id]), $message);
    }

    private function summary(ContactMessage $message): array
    {
        return [
            'ref' => $message->ref,
            'name' => $message->name,
            'contact' => $message->contact,
            'contact_type' => filter_var($message->contact, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone',
            'profile' => $message->profile,
            'excerpt' => mb_strimwidth($message->message, 0, 140, '…'),
            'status' => $message->status,
            'assignee' => $message->assignee?->only('id', 'name'),
            'created_at' => $message->created_at->toIso8601String(),
            'handled_at' => $message->handled_at?->toIso8601String(),
        ];
    }
}
