<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\ProfileRequest;
use App\Http\Resources\ClientResource;
use App\Models\Organisme;
use App\Services\AvatarService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    public function show(Request $request): ClientResource
    {
        return new ClientResource($request->user());
    }

    public function update(ProfileRequest $request): ClientResource
    {
        $request->user()->update($request->validated());

        return $this->show($request);
    }

    public function storeAvatar(Request $request, AvatarService $avatars): ClientResource
    {
        $request->validate(['avatar' => ['bail', 'required', 'file', 'mimes:jpg,png,webp', 'max:5120', 'dimensions:min_width=64,min_height=64,max_width=4100,max_height=4100']]);
        $avatars->store($request->user(), $request->file('avatar'));

        return $this->show($request);
    }

    public function destroyAvatar(Request $request, AvatarService $avatars): ClientResource
    {
        $avatars->remove($request->user());

        return $this->show($request);
    }

    /** Remplace toute la sélection ; une liste vide retire les assurances. */
    public function syncOrganismes(Request $request): ClientResource
    {
        $data = $request->validate([
            'organismes' => ['present', 'array', 'max:20'],
            'organismes.*' => ['integer', 'distinct', Rule::exists('organismes', 'id')->whereIn('status', Organisme::LISTED)],
        ]);
        $request->user()->organismes()->sync($data['organismes']);
        $request->user()->load('organismes');

        return $this->show($request);
    }
}
