<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    private function getFormattedUser(int $userId): ?array
    {
        $user = DB::table('users')
            ->select(
                'id',
                'name',
                'username',
                'role',
                'nip',
                'jenis_kelamin',
                'golongan',
                'no_hp'
            )
            ->where('id', $userId)
            ->first();

        if (!$user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'role' => $user->role,
            'nip' => $user->nip,
            'jenis_kelamin' => $user->jenis_kelamin,
            'golongan' => $user->golongan,
            'no_hp' => $user->no_hp,
        ];
    }

    private function createSanctumToken(int $userId, string $tokenName = 'android-session'): string
    {
        $plainTextSecret = Str::random(40);
        $now = now();

        $tokenId = DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => 'App\\Models\\User',
            'tokenable_id' => $userId,
            'name' => $tokenName,
            'token' => hash('sha256', $plainTextSecret),
            'abilities' => json_encode(['*']),
            'last_used_at' => null,
            'expires_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $tokenId . '|' . $plainTextSecret;
    }

    private function deleteAllUserTokens(int $userId): void
    {
        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\\Models\\User')
            ->where('tokenable_id', $userId)
            ->delete();
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = DB::table('users')
            ->where('username', $credentials['username'])
            ->first();

        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Username atau password salah.',
            ], 401);
        }

        $this->deleteAllUserTokens($user->id);
        $token = $this->createSanctumToken($user->id, 'android-session');

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil.',
            'token' => $token,
            'user' => $this->getFormattedUser($user->id),
        ]);
    }

    public function user(Request $request)
    {
        return response()->json([
            'success' => true,
            'user' => $this->getFormattedUser($request->user()->id),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $authUser = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => [
                'required',
                'string',
                'max:255',
                Rule::unique('users', 'username')->ignore($authUser->id),
            ],
            'no_hp' => ['nullable', 'string', 'max:20'],
        ]);

        $currentUser = DB::table('users')
            ->where('id', $authUser->id)
            ->first();

        $usernameChanged = $currentUser->username !== $validated['username'];

        DB::table('users')
            ->where('id', $authUser->id)
            ->update([
                'name' => $validated['name'],
                'username' => $validated['username'],
                'no_hp' => $validated['no_hp'] ?? null,
                'updated_at' => now(),
            ]);

        if ($usernameChanged) {
            $this->deleteAllUserTokens($authUser->id);

            return response()->json([
                'success' => true,
                'message' => 'Profil berhasil diperbarui. Silakan login kembali karena username telah berubah.',
                'requires_login' => true,
                'user' => $this->getFormattedUser($authUser->id),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Profil berhasil diperbarui.',
            'requires_login' => false,
            'user' => $this->getFormattedUser($authUser->id),
        ]);
    }

    public function updatePassword(Request $request)
    {
        $authUser = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = DB::table('users')
            ->where('id', $authUser->id)
            ->first();

        if (!Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Password saat ini salah.',
            ], 422);
        }

        if (Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Password baru harus berbeda dari password saat ini.',
            ], 422);
        }

        DB::table('users')
            ->where('id', $authUser->id)
            ->update([
                'password' => Hash::make($validated['password']),
                'updated_at' => now(),
            ]);

        $this->deleteAllUserTokens($authUser->id);

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diubah. Silakan login kembali.',
            'requires_login' => true,
        ]);
    }

    public function logout(Request $request)
    {
        $currentToken = $request->user()->currentAccessToken();

        if ($currentToken) {
            DB::table('personal_access_tokens')
                ->where('id', $currentToken->id)
                ->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logout berhasil.',
        ]);
    }

    public function biometricLogin(Request $request)
    {
        $validated = $request->validate([
            'credential_id' => ['required', 'string', 'max:255'],
        ]);

        $credential = DB::table('biometric_credentials')
            ->where('credential_id', $validated['credential_id'])
            ->where('is_active', true)
            ->first();

        if (!$credential) {
            return response()->json([
                'success' => false,
                'message' => 'Credential biometrik tidak valid atau sudah tidak aktif.',
            ], 401);
        }

        $user = DB::table('users')
            ->where('id', $credential->user_id)
            ->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Credential biometrik tidak valid atau sudah tidak aktif.',
            ], 401);
        }

        $this->deleteAllUserTokens($user->id);
        $token = $this->createSanctumToken($user->id, 'android-session');

        DB::table('biometric_credentials')
            ->where('id', $credential->id)
            ->update([
                'last_used_at' => now(),
                'updated_at' => now(),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Login biometrik berhasil.',
            'token' => $token,
            'user' => $this->getFormattedUser($user->id),
        ]);
    }

    public function biometricRegister(Request $request)
    {
        $validated = $request->validate([
            'credential_id' => [
                'required',
                'string',
                'max:255',
                'unique:biometric_credentials,credential_id',
            ],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $userId = $request->user()->id;
        $now = now();

        $credentialId = DB::table('biometric_credentials')->insertGetId([
            'user_id' => $userId,
            'credential_id' => $validated['credential_id'],
            'device_name' => $validated['device_name'] ?? null,
            'is_active' => true,
            'last_used_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $credential = DB::table('biometric_credentials')
            ->where('id', $credentialId)
            ->first();

        return response()->json([
            'success' => true,
            'message' => 'Credential biometrik berhasil didaftarkan.',
            'credential' => [
                'id' => $credential->id,
                'credential_id' => $credential->credential_id,
                'device_name' => $credential->device_name,
                'is_active' => (bool) $credential->is_active,
            ],
        ]);
    }
    public function biometricResetPassword(Request $request)
    {
        $validated = $request->validate([
            'credential_id' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $credential = DB::table('biometric_credentials')
            ->where('credential_id', $validated['credential_id'])
            ->where('is_active', true)
            ->first();

        if (!$credential) {
            return response()->json([
                'success' => false,
                'message' => 'Credential biometrik tidak valid atau sudah tidak aktif.',
            ], 401);
        }

        $user = DB::table('users')
            ->where('id', $credential->user_id)
            ->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Akun pengguna tidak ditemukan.',
            ], 404);
        }

        if (Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Password baru harus berbeda dari password sebelumnya.',
            ], 422);
        }

        DB::table('users')
            ->where('id', $user->id)
            ->update([
                'password' => Hash::make($validated['password']),
                'updated_at' => now(),
            ]);

        $this->deleteAllUserTokens($user->id);

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil direset. Silakan login dengan password baru.',
        ]);
    }
}