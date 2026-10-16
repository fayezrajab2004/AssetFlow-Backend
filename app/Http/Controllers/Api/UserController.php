<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Users\ManageUserRequest;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Requests\Users\UpdateUserStatusRequest;
use App\Http\Resources\Users\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function index(ManageUserRequest $request): AnonymousResourceCollection
    {
        $users = User::where('organization_id', $request->user()->organization_id)
            ->orderBy('id', 'desc')
            ->get();

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = new User;
        $user->name = $data['name'];
        $user->email = $data['email'];
        $user->role = $data['role'];
        $user->password = Hash::make($data['password']);
        $user->status = 'active';
        $user->organization_id = $request->user()->organization_id;
        $user->save();

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function show(ManageUserRequest $request, int $user): UserResource
    {
        return new UserResource($this->findUser($request, $user));
    }

    public function update(UpdateUserRequest $request, int $user): UserResource
    {
        $target = $this->findUser($request, $user);
        $data = $request->validated();

        foreach (['name', 'email', 'role'] as $field) {
            if (array_key_exists($field, $data)) {
                $target->{$field} = $data[$field];
            }
        }

        if (array_key_exists('password', $data)) {
            $target->password = Hash::make($data['password']);
        }

        $target->save();

        return new UserResource($target);
    }

    public function updateStatus(UpdateUserStatusRequest $request, int $user): UserResource
    {
        $target = $this->findUser($request, $user);
        $target->status = $request->validated('status');
        $target->save();

        return new UserResource($target);
    }

    private function findUser(ManageUserRequest $request, int $user): User
    {
        return User::where('organization_id', $request->user()->organization_id)
            ->findOrFail($user);
    }
}
