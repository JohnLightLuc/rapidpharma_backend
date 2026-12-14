<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\InviteRequest;
use App\Http\Resources\AdminResource;
use App\Http\Resources\AuditLogResource;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Services\AdminInvitationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return AdminResource::collection(Admin::orderBy('name')->get());
    }

    public function roles(): JsonResponse
    {
        return response()->json(['data' => collect(config('roles'))->map(fn (array $role, string $key) => ['role' => $key, 'label' => $role['label'], 'description' => $role['description']])->values()]);
    }

    public function invite(InviteRequest $request, AdminInvitationService $invitations): JsonResponse
    {
        $admin = Admin::create($request->safe()->except('message') + ['status' => 'invited', 'invited_by' => $request->user()->id])->refresh();
        $request->user()->audit('Administrateur invité', $admin->email, ['role' => $admin->role]);
        $invitations->send($admin, $request->validated('message'));

        return (new AdminResource($admin))->response()->setStatusCode(201);
    }

    /** Le lien précédent cesse de fonctionner. */
    public function resend(Request $request, Admin $admin, AdminInvitationService $invitations): AdminResource
    {
        if ($admin->status !== 'invited') {
            throw new ApiException(409, 'not_invited', "Ce compte n'a pas d'invitation en attente.");
        }
        $request->user()->audit('Invitation renvoyée', $admin->email);
        $invitations->send($admin);

        return new AdminResource($admin);
    }

    public function update(Request $request, Admin $admin): AdminResource
    {
        $data = $request->validate([
            'role' => ['sometimes', 'required', Rule::in(array_keys(config('roles')))],
            'status' => ['sometimes', 'required', 'in:active,disabled'],
        ]);
        $actor = $request->user();
        if ($admin->is($actor)) {
            throw new ApiException(422, 'own_account', 'Vous ne pouvez pas modifier votre propre rôle ni désactiver votre compte.');
        }

        DB::transaction(function () use ($admin, $actor, $data) {
            // Deux super-administrateurs ne peuvent pas se désactiver l'un l'autre au même instant (RG-13).
            $supers = Admin::where('role', 'super')->where('status', 'active')->orderBy('id')->lockForUpdate()->pluck('id');
            if (! $supers->contains($actor->id)) {
                throw new ApiException(403, 'role_forbidden', 'Votre rôle ne permet pas cette action.');
            }

            $admin->refresh();
            if (($data['status'] ?? null) === 'active' && $admin->status === 'invited') {
                throw new ApiException(409, 'invitation_pending', "Ce compte sera actif quand l'invitation aura été acceptée.");
            }

            $admin->fill($data);
            if ($admin->isDirty('role')) {
                $actor->audit('Rôle modifié', $admin->email, ['from' => $admin->getOriginal('role'), 'to' => $admin->role]);
            }
            if ($admin->isDirty('status')) {
                $actor->audit($admin->status === 'active' ? 'Compte réactivé' : 'Compte désactivé', $admin->email);
            }
            if ($admin->status === 'disabled') {
                $admin->fill(['invite_token' => null, 'invite_expires_at' => null]);
                $admin->tokens()->delete();
            }
            $admin->save();
        });

        return new AdminResource($admin);
    }

    public function journal(Request $request): AnonymousResourceCollection
    {
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? null;

        return AuditLogResource::collection(
            AuditLog::with('admin')->when($q, fn ($query) => $query->where(fn ($w) => $w->whereAny(['action', 'target'], 'like', $like = '%'.addcslashes($q, '%_\\').'%')->orWhereHas('admin', fn ($a) => $a->where('name', 'like', $like))))
                ->latest()->latest('id')->paginate(50)->withQueryString()
        );
    }
}
