<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Users\ManageUserRequest;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Requests\Users\UpdateUserStatusRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function index(ManageUserRequest $request): JsonResponse
    {
        $users = User::where('organization_id', $request->user()->organization_id)
            ->orderBy('id', 'desc')
            ->get();

        return response()->json($users);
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

        return response()->json($user, 201);
    }

    public function show(ManageUserRequest $request, int $user): JsonResponse
    {
        return response()->json($this->findUser($request, $user));
    }

    public function update(UpdateUserRequest $request, int $user): JsonResponse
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

        return response()->json($target);
    }

    public function updateStatus(UpdateUserStatusRequest $request, int $user): JsonResponse
    {
        $target = $this->findUser($request, $user);
        $target->status = $request->validated('status');
        $target->save();

        return response()->json($target);
    }

    private function findUser(ManageUserRequest $request, int $user): User
    {
        return User::where('organization_id', $request->user()->organization_id)
            ->findOrFail($user);
    }
}
