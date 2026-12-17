<?php

namespace LaravelSuite\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * خدمة إدارة المستخدمين (إنشاء، تعديل، حذف، وبحث) متوافقة مع موديل المستخدم في Laravel.
 */
class UserService
{
    /**
     * إنشاء مستخدم جديد مع تشفير كلمة المرور تلقائياً.
     *
     * @param  array{name: string, email: string, password: string, verified?: bool}  $data
     *
     * @throws InvalidArgumentException إذا كان البريد الإلكتروني مسجلاً مسبقاً
     */
    public function createUser(array $data): Model
    {
        $modelClass = $this->userModelClass();

        if ($modelClass::query()->where('email', $data['email'])->exists()) {
            throw new InvalidArgumentException('البريد الإلكتروني مستخدم بالفعل.');
        }

        $attributes = [
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
        ];

        if ($data['verified'] ?? true) {
            $attributes['email_verified_at'] = now();
        }

        return $modelClass::query()->create($attributes);
    }

    /**
     * تعديل بيانات مستخدم حالي (مع تشفير كلمة المرور إذا تم تمريرها).
     *
     * @param  array{name?: string, email?: string, password?: string|null}  $data
     */
    public function updateUser(Model $user, array $data): Model
    {
        $updates = [];

        if (isset($data['name'])) {
            $updates['name'] = $data['name'];
        }

        if (isset($data['email'])) {
            $updates['email'] = $data['email'];
        }

        if (! empty($data['password'])) {
            $updates['password'] = Hash::make($data['password']);
        }

        $user->update($updates);

        return $user->fresh();
    }

    /**
     * حذف مستخدم من النظام.
     */
    public function deleteUser(Model $user): bool
    {
        return (bool) $user->delete();
    }

    /**
     * البحث عن مستخدم بالبريد الإلكتروني.
     */
    public function findByEmail(string $email): ?Model
    {
        $modelClass = $this->userModelClass();

        return $modelClass::query()->where('email', $email)->first();
    }

    /**
     * @return class-string<Model>
     */
    private function userModelClass(): string
    {
        return config('auth.providers.users.model', 'App\\Models\\User');
    }
}
