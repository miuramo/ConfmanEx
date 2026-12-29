<?php

namespace App\Http\Controllers;

use App\Mail\RegistrationConfirmation;
use App\Models\Regist;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class RegistController extends Controller
{
    //
    public function index()
    {
        // 参加登録の一覧を表示する
        return view('regist.index');
    }
    /**
     * 参加登録を開始する
     */
    public function create()
    {
        $allowed_users = [];
        $canRegist = false;
        if (Setting::getval('REG_START_FOR_PCACC')) {
            if (auth()->user()->can('role_any', 'pc|acc')) {
                $canRegist = true;
                $allowed_users[] = "PC長・会計担当";
            }
        }
        if (Setting::getval('REG_START_FOR_REVIEWERS')) {
            if (auth()->user()->can('role_any', 'reviewer|metareviewer')) {
                $canRegist = true;
                $allowed_users[] = "査読者";
            }
        }
        if (Setting::getval('REG_START_FOR_ACCEPTED_AUTHORS')) {
            if (auth()->user()->can('has_accepted_papers')) {
                $canRegist = true;
                $allowed_users[] = "採録著者";
            }
        }
        if (Setting::getval('REG_START_FOR_VALID_AUTHORS')) {
            if (auth()->user()->can('has_submitted_papers')) {
                $canRegist = true;
                $allowed_users[] = "投稿完了済み著者";
            }
        }
        if (Setting::getval('REG_START_FOR_ALL')) {
            $canRegist = true;
            $allowed_users[] = "アカウント保持者全員";
        }

        if (!$canRegist) {
            if (count($allowed_users) == 0) {
                return redirect()->route('regist.index')->with('feedback.error', '参加登録の権限がありません。（現在は誰も登録できません。）');
            } else {
                $alu = implode('、', $allowed_users);
                return redirect()->route('regist.index')->with('feedback.error', '参加登録の権限がありません。（現在は' . $alu . 'が登録できます。）');
            }
        }

        $reg = Regist::firstOrCreate([
            'user_id' => auth()->id(),
        ]);

        if ($reg) {
            // 参加登録が既に存在する場合は、編集画面にリダイレクト
            return redirect()->route('regist.edit', ['regist' => $reg->id]);
        }
        // 参加登録のフォームを表示する
        return back()->with('feedback.error', '参加登録エラー');
    }

    public function create_for_sponsors($token = null)
    {
        if ($token !== Regist::sponsortoken()) {
            return redirect()->route('regist.index')->with('feedback.error', '不正なスポンサー参加登録トークンです。');
        }
        $reg = Regist::firstOrCreate([
            'user_id' => auth()->id(),
        ]);
        if ($reg) {
            // 参加登録が既に存在する場合は、編集画面にリダイレクト
            return redirect()->route('regist.editwithtoken', ['regist' => $reg->id, 'token' => $reg->token()]);
        }
        // 参加登録のフォームを表示する
        return redirect()->route('regist.index')->with('feedback.error', '参加登録エラー');
    }
    public function create_for_admin($user_id)
    {
        if (!auth()->user()->can('role_any', 'pc|acc')) {
            return redirect()->route('regist.index')->with('feedback.error', '参加登録の代理入力の権限がありません。');
        }
        if (!is_numeric($user_id)) {
            return redirect()->route('regist.index')->with('feedback.error', '不正なユーザIDです。');
        }
        $reg = Regist::firstOrCreate([
            'user_id' => $user_id,
        ]);
        if ($reg) {
            // 参加登録が既に存在する場合は、編集画面にリダイレクト
            return redirect()->route('regist.editwithtoken', ['regist' => $reg->id, 'token' => $reg->token()]);
        }
        // 参加登録のフォームを表示する
        return redirect()->route('regist.index')->with('feedback.error', '参加登録エラー');
    }
    public static function allowed_users_string()
    {
        $allowed_users = [];
        if (Setting::getval('REG_START_FOR_PCACC')) {
            $allowed_users[] = "PC長・会計担当";
        }
        if (Setting::getval('REG_START_FOR_REVIEWERS')) {
            $allowed_users[] = "査読者";
        }
        if (Setting::getval('REG_START_FOR_ACCEPTED_AUTHORS')) {
            $allowed_users[] = "採録著者";
        }
        if (Setting::getval('REG_START_FOR_VALID_AUTHORS')) {
            $allowed_users[] = "投稿完了済み著者";
        }
        if (Setting::getval('REG_START_FOR_ALL')) {
            $allowed_users[] = "アカウント保持者全員";
        }
        if (count($allowed_users) == 0) {
            return "現在は誰も登録できません。会計担当者またはPC長に設定を依頼してください。";
        } else {
            $alu = implode('、', $allowed_users);
            return "現在は" . $alu . "が登録できます。";
        }
        return $res;
    }

    public function entry()
    {
        // 参加登録のエントリーフォームを表示する
        return view('regist.entry');
    }

    /**
     * スポンサー向け参加登録URLまたは管理者による代理入力から編集画面にはいると、tokenが設定される。
     * tokenが設定されていると、RegistCheckコンポーネントのdoregistでの期限チェックがスキップされる。
     */
    public function edit($id, $token = null)
    {
        if (!is_numeric($id)) {
            return redirect()->route('regist.index')->with('feedback.error', '不正な参加登録IDです。');
        }
        // 参加登録の編集フォームを表示する
        $reg = Regist::findOrFail($id);
        $with_token = false;
        // tokenが指定されている場合、tokenを確認する。ログインユーザなら誰でもいつでも編集可能。
        if ($token !== null) {
            if ($reg->token() !== $token) {
                return redirect()->route('regist.index')->with('feedback.error', '不正な参加登録編集トークンです。');
            }
            $with_token = true;
        } else if ($reg->user_id !== auth()->id()) {
            return redirect()->route('regist.index')->with('feedback.error', '他のユーザの参加登録を編集することはできません。');
        }
        if ($reg->locked) {
            return redirect()->route('regist.index')->with('feedback.error', 'この参加登録は編集ロックされています。');
        }
        if ($with_token || auth()->user()->can('can_edit_registration', $reg)) {
            $reg->valid = false; // 編集開始時点で無効にする
            $reg->save();
            return view('regist.edit', ['regist' => $reg])->with('regid', $id)->with('reg', $reg)->with('token', $token);
        } else {
            return redirect()->route('regist.index')->with('feedback.error', '現在は参加登録の編集はできません。');
        }
    }
    public function show($id, $token = null)
    {
        if (!is_numeric($id)) {
            return redirect()->route('regist.index')->with('feedback.error', '不正な参加登録IDです。');
        }
        // 参加登録の確認画面フォームを表示する
        $reg = Regist::findOrFail($id);
        $with_token = false;
        // tokenが指定されている場合、tokenを確認する。ログインユーザなら誰でもいつでも編集可能。
        if ($token !== null) {
            if ($reg->token() !== $token) {
                return redirect()->route('regist.index')->with('feedback.error', '不正な参加登録参照トークンです。');
            }
            $with_token = true;
        } else if ($reg->user_id !== auth()->id()) {
            return redirect()->route('regist.index')->with('feedback.error', '他のユーザの参加登録を参照することはできません。');
        }
        return view('regist.show', ['regist' => $reg])->with('regid', $id)->with('reg', $reg);
    }

    public function preview($id, string $key = 'foradmin')
    {
        if (!is_numeric($id)) {
            return redirect()->route('regist.index')->with('feedback.error', '不正な参加登録IDです。');
        }

        $reg = Regist::findOrFail($id);
        if ($key === 'foradmin') {
            abort_unless(auth()->user()->can('role_any', 'pc|acc'), 403);
        } else {
            abort_unless(hash_equals($reg->token(), $key), 403);
        }

        return view('regist.show', ['regist' => $reg])->with('regid', $id)->with('reg', $reg);
    }

    public function edit_dummy(string $key = 'foradmin')
    {
        if ($key === 'foradmin') {
            abort_unless(auth()->user()->can('role_any', 'pc|acc'), 403);
        } elseif (!str_starts_with($key, Regist::previewkey())) {
            abort(403);
        }
        $sha1 = Regist::previewkey(7);
        $enqs = \App\Models\Enquete::needForRegist();
        $enqans = [];

        return view('regist.edit_dummy', compact('enqs', 'enqans', 'sha1', 'key'));
    }

    public function email($id)
    {
        if (!is_numeric($id)) {
            return redirect()->route('regist.index')->with('feedback.error', '不正な参加登録IDです。');
        }
        // 参加登録の編集フォームを表示する
        $reg = Regist::findOrFail($id);
        if ($reg->user_id !== auth()->id()) {
            return redirect()->route('regist.index')->with('feedback.error', '他のユーザの参加登録を編集することはできません。');
        }
        if ($reg->valid) {
            // メール送信処理を実行
            Mail::to($reg->user)->send(new RegistrationConfirmation($reg));
            return redirect()->route('regist.index')->with('feedback.success', '参加登録内容をメールで送信しました。');
        } else {
            return redirect()->route('regist.edit', ['regist' => $id])->with('feedback.error', '参加登録内容が無効です。');
        }
    }
    /**
     * 参加登録をキャンセルにする（PC、会計担当のみ）
     * valid = false
     * canceled = true
     * canceled_at = now()
     */
    public function cancel($id, $iscancel = true)
    {
        if (!auth()->user()->can('role_any', 'pc|acc')) {
            return redirect()->route('regist.index')->with('feedback.error', '参加キャンセルの権限がありません。');
        }
        if (!is_numeric($id)) {
            return redirect()->route('role.top', ['role' => 'acc'])->with('feedback.error', '不正な参加登録IDです。');
        }
        // 参加登録の編集フォームを表示する
        $reg = Regist::findOrFail($id);
        if ($iscancel) {
            $reg->valid = false;
            $reg->canceled = true;
            $reg->canceled_at = now();
            $reg->save();
            return redirect()->route('role.top', ['role' => 'acc'])->with('feedback.success', $reg->user->name . 'さんの登録をキャンセルしました。');
        } else {
            // キャンセルを元に戻す
            $reg->valid = true;
            $reg->canceled = false;
            $reg->canceled_at = null;
            $reg->save();
            return redirect()->route('role.top', ['role' => 'acc'])->with('feedback.success', $reg->user->name . 'さんのキャンセルを解除しました。');
        }
    }

    /**
     * 関連アンケートも含めて、参加登録を削除する
     */
    public function destroy($id)
    {
        if (!is_numeric($id)) {
            return redirect()->route('regist.index')->with('feedback.error', '不正な参加登録IDです。');
        }
        $pcacc = auth()->user()->can('role_any', 'pc|acc');
        $is_owner = false;
        $reg = Regist::find($id);
        if ($reg && $reg->user_id === auth()->id()) {
            $is_owner = true;
        }
        if (!$pcacc && !$is_owner) {
            return redirect()->route('regist.index')->with('feedback.error', '他のユーザの参加登録を削除することはできません。');
        }
        // 管理者(pcacc)はいつでも削除可能
        // ユーザ本人は、申込種別に対応する期間中であれば削除可能
        $can_delete = $reg && auth()->user()->can('can_delete_registration', $reg);
        if (!$pcacc && !$can_delete) {
            return redirect()->route('regist.index')->with('feedback.error', '現在は参加登録の削除はできません。');
        }

        // 参加登録を削除する
        $reg->delete();

        // アンケート実体も削除
        // 対象アンケートは、Enquete.withpaper = false 
        $enqIDs = \App\Models\Enquete::where('withpaper', false)->pluck('id')->toArray();
        \App\Models\EnqueteAnswer::where('user_id', $reg->user_id)
            ->whereIn('enquete_id', $enqIDs)
            ->delete();
        return back()->with('feedback.success', '参加登録を削除しました。');
    }

    /**
     * 参加登録をまとめて編集ロックまたは解除する
     */
    public function manage_locked()
    {
        if (!auth()->user()->can('role_any', 'pc|acc')) {
            return redirect()->route('regist.index')->with('feedback.error', '編集ロックの管理権限がありません。');
        }
        $regists = Regist::with('user')
            ->orderByRaw('CASE WHEN submitted_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('submitted_at')
            ->get();

        return view('admin.manage_locked', compact('regists'));
    }

    public function update_locked(Request $request)
    {
        if (!auth()->user()->can('role_any', 'pc|acc')) {
            return redirect()->route('regist.index')->with('feedback.error', '編集ロックの管理権限がありません。');
        }
        // lock/unlock: submitted_at から delay_hours 時間経過した参加登録をサーバ側で対象にする
        // do_lock/do_unlock: チェックを入れた参加登録を対象とする（管理画面のフォームから）
        $validated = $request->validate([
            'action' => ['required', 'in:lock,unlock,do_lock,do_unlock'],
            'delay_hours' => ['required_if:action,lock,unlock', 'numeric', 'min:0'],
            'chk' => ['array'],
            'chk.*' => ['integer'],
        ]);

        $isLock = in_array($validated['action'], ['lock', 'do_lock']);

        $target = Regist::where('valid', true)
            ->whereNotNull('submitted_at');
        if (in_array($validated['action'], ['lock', 'unlock'])) {
            $cutoff = now()->subHours((float) $validated['delay_hours']);
            $target->where('submitted_at', '<=', $cutoff);
        } else {
            $target->whereIn('id', $request->input('chk', []));
        }
        $count = (clone $target)->count();

        $target->update(['locked' => $isLock]);

        $action = $isLock ? 'ロック' : 'ロック解除';

        return redirect()->route('regist.manage_locked')
            ->with('feedback.success', "{$count}件の有効な参加登録を{$action}しました。");
    }
}
