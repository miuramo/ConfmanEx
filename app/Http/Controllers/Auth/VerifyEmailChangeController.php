<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;

class VerifyEmailChangeController extends Controller
{
    public function __invoke(int $id, string $hash): RedirectResponse
    {
        $user = User::findOrFail($id);

        abort_unless(
            $user->pending_email !== null && hash_equals(sha1($user->pending_email), $hash),
            403
        );

        if (User::where('email', $user->pending_email)->where('id', '!=', $user->id)->exists()) {
            $user->pending_email = null;
            $user->save();

            return redirect()->route('profile.edit')
                ->with('feedback.error', 'このメールアドレスは他のユーザーに使用されています。プロフィールから別のアドレスを指定してください。');
        }

        $user->email = $user->pending_email;
        $user->pending_email = null;
        $user->email_verified_at = now();
        $user->save();

        event(new Verified($user));

        return redirect()->route('profile.edit')
            ->with('status', 'profile-updated')
            ->with('feedback.success', 'メールアドレスを確認し、変更しました。');
    }
}
