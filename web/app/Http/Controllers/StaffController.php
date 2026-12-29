<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Notifications\StaffInvitation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class StaffController extends Controller
{
    private function checkAdmin(Request $request): void
    {
        $admin = $request->user();

        abort_unless(
            $admin->active &&
            $admin->hasVerifiedEmail() &&
            $admin->role?->code === 'admin',
            403
        );
    }

    public function store(Request $request)
    {
        $this->checkAdmin($request);

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|string|email|max:254',
            'role' => 'required|string|in:officer,responder',
        ]);

        $email = mb_strtolower(trim($data['email']));

        $role = Role::where(
            'code',
            $data['role']
        )->firstOrFail();

        try {

            $staff = $role->users()->create([
                'name' => $data['name'],
                'email' => $email,
                'password' => Str::random(64),
            ]);

        } catch (UniqueConstraintViolationException $e) {

            return back()->withErrors([
                'email' => 'This email already has an account.'
            ]);
        }

        \App\Services\LiveUpdates::after('staff');
        return $this->invite($staff);
    }

    public function update(Request $request, int $id)
    {
        $this->checkAdmin($request);

        $action = $request->validate([
            'action' => 'required|string|in:role,disable,enable,resend',
        ])['action'];

        $staff = DB::transaction(function () use (
            $request,
            $id,
            $action
        ) {

            $staff = User::whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                in_array(
                    $staff->role?->code,
                    ['officer', 'responder'],
                    true
                ),
                403
            );

            abort_unless(
                $staff->active === ($action !== 'enable'),
                409
            );

            if ($action === 'role') {

                $data = $request->validate([
                    'role' => 'required|string|in:officer,responder'
                ]);

                $staff->role()->associate(
                    Role::where(
                        'code',
                        $data['role']
                    )->firstOrFail()
                );

            } elseif ($action === 'disable') {

                $staff->active = false;
                $staff->password = Str::random(64);

                $staff->setRememberToken(Str::random(60));

                Password::deleteToken($staff);

            } elseif ($action === 'enable') {

                $staff->active = true;
            }

            $staff->save();
            \App\Services\LiveUpdates::after('staff');

            return $staff;
        });

        if (in_array($action, ['enable', 'resend'], true)) {
            return $this->invite($staff);
        }

        return back()->with(
            'notice',
            $action === 'disable'
                ? 'Account disabled.'
                : 'Role saved.'
        );
    }

    private function invite(User $staff)
    {
        try {

            $status = Password::sendResetLink(
                [
                    'id' => $staff->id,
                    'email' => $staff->email,
                    'active' => true
                ],
                fn ($user, $token) =>
                    $user->notify(
                        new StaffInvitation($token)
                    )
            );

            if ($status === Password::ResetLinkSent) {

                return to_route('dashboard', [
                    'role' => 'admin'
                ])->with(
                    'notice',
                    'Invitation sent to ' . $staff->email . '.'
                );
            }

        } catch (\Throwable $e) {

            report($e);
        }

        return to_route('dashboard', [
            'role' => 'admin'
        ])->withErrors([
            'invite' => 'Account saved. Check email settings and resend the link in a minute.'
        ]);
    }
}