<?php

namespace App\Models;

use App\Mail\ForAuthor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class MailTemplate extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'from',
        'to',
        'cc',
        'bcc',
        'subject',
        'body',
        'name',
        'category_id',
        'lastsent'
    ];

    /**
     * Role member追加から呼ばれる。
     */
    public static function bundleUser(array $uids, string $sub, string $body): void
    {
        $targets = User::whereIn('id', $uids)->get();
        $mt = MailTemplate::create();
        $mt->from = "[:MAILFROM:]";
        $mt->to = "userid(" . implode(", ", $uids) . ")";
        $mt->subject = $sub;
        $mt->body = $body;
        $mt->lastsent = date("Y-m-d H:i:s");
        $mt->user_id = auth()->user()->id;
        $mt->save();
        if (isset($targets)) foreach ($targets as $target) {
            (new ForAuthor($target, $mt))->process_send();
        }
    }

    public function getreplacetxt(Paper|User $p_or_u): array
    {
        if (strpos(get_class($p_or_u), "User") > 0) {
            $replacetxt["UID"] = $p_or_u->id;
            $replacetxt["NAME"] = $p_or_u->name;
            $replacetxt["AFFIL"] = $p_or_u->affil;
            $replacetxt["EMAIL"] = $p_or_u->email;
            $replacetxt["URL_FORGETPASS"] = route('password.request');
        } else {
            $replacetxt["PID"] = $p_or_u->id_03d();
            $replacetxt["TITLE"] = $p_or_u->title;
            $subid = $p_or_u->submits->first()->id;
            $sub = Submit::find($subid);
            $accid = $sub->accept_id;
            $replacetxt["ACCNAME"] = Accept::find($accid)->name;
            $replacetxt["BOOTH"] = $sub->booth ?? "(未設定)";
            $replacetxt["CATNAME"] = Category::find($p_or_u->category_id)->name;
            $replacetxt["OWNER"] = $p_or_u->paperowner->affil . " " . $p_or_u->paperowner->name . " 様";
            $replacetxt["AUTHORS"] = $p_or_u->bibauthors(true);
            $replacetxt["ABSTRACT"] = $p_or_u->abst;
            $replacetxt["BIBINFO_ERROR"] = $p_or_u->bibinfo_error();
        }
        $replacetxt["CONFTITLE"] = Setting::getval("CONFTITLE");
        $replacetxt["CONFURL"] = Setting::getval("CONF_URL");
        $replacetxt["APP_URL"] = env('APP_URL');
        $replacetxt["SYSTEM_URL"] = env('APP_URL');
        $replacetxt["URL"] = env('APP_URL');
        return $replacetxt;
    }
    public function make_subject(array $replacetxt): string
    {
        $sub = $this->subject;
        foreach ($replacetxt as $rpk => $rpv) {
            $sub = str_replace("[:" . $rpk . ":]", $rpv, $sub);
        }
        return $sub;
    }
    public function make_body(array $replacetxt): string
    {
        $body = $this->body;
        foreach ($replacetxt as $rpk => $rpv) {
            $body = str_replace("[:" . $rpk . ":]", $rpv, $body);
        }
        $body .= "\n\n-----\n[" . env("APP_NAME") . "](" . env("APP_URL") . ")";
        return $body;
    }
    public function handle_to()
    {
        // && や || を、セミコロンに変換する
        // $this->to = str_replace("&&", ";", $this->to);
        // $this->to = str_replace("||", ";", $this->to);
        // toをセミコロンまたは && または || で分割する
        $toary = preg_split('/\s*(&&|\|\||;)\s*/', $this->to);
        $toary = array_map("trim", $toary);
        $merged = []; // new Collection(); // Papersという名前だが、Users が混じる可能性もある。
        foreach ($toary as $one_to) {
            if (strlen($one_to) > 1) {
                eval("\$tmppapers = \App\Models\MailTemplate::mt_{$one_to} ;");
                if (isset($tmppapers)) $merged[] = $tmppapers;
                unset($tmppapers);
            }
        }
        $col = new Collection();
        foreach ($merged as $m) {
            if (is_array($m)) {
                foreach ($m as $n) $col->add($n);
            } else if (get_class($m) == 'Illuminate\Database\Eloquent\Collection') {
                $col = $col->merge($m);
            }
        }
        return $col;
    }
    public function first_item(): User|Paper|null
    {
        $papers = $this->handle_to();
        if (isset($papers) && isset($papers[0])) {
            if (is_array($papers[0])) {
                Log::error("MailTemplate ID {$this->id} のhandle_to()の結果の最初の要素が配列になっているため、first_item()はnullを返します。toの書式を確認してください。");
                return null;
            } else return $papers[0];
        } else return null;
    }

    /**
     * 便宜上、papersにいれているが、中身はPaper or Userの配列
     */
    public function targets()
    {
        $papers = $this->handle_to();
        if (isset($papers)) return $papers;
        return null;
    }
    public function numpaper(): int
    {
        $papers = $this->handle_to();
        if (isset($papers)) return count($papers);
        return 0;
    }

    /**
     * 雛形のコピーを作成
     */
    public static function makecopy(int $mtid): MailTemplate
    {
        $mt = MailTemplate::find($mtid);
        $newmt = $mt->replicate(); // copy data
        // reset lastsent
        $newmt->lastsent = null;
        $newmt->save();
        return $newmt;
    }

    /**
     * カテゴリの投稿すべて
     */
    public static function mt_category(int $cat): Collection
    {
        return Paper::where('category_id', $cat)->get();
    }

    /**
     * 採択
     */
    public static function mt_accept(int ...$cats): Collection
    {
        $papers = Collection::make();
        foreach ($cats as $cat) {
            $accept_ids = Accept::where('judge', '>', 0)->pluck("id")->toArray();
            $subs = Submit::where('category_id', $cat)->whereIn('accept_id', $accept_ids)->orderBy('paper_id')->get();
            foreach ($subs as $sub) {
                if ($sub->paper) $papers->add($sub->paper);
            }
        }
        return $papers;
    }
    /**
     * 不採択（未判定は含まない）
     */
    public static function mt_reject(int ...$cats): Collection
    {
        $papers = Collection::make();
        foreach ($cats as $cat) {
            $accept_ids = Accept::where('judge', '<', 0)->pluck("id")->toArray();
            $subs = Submit::where('category_id', $cat)->whereIn('accept_id', $accept_ids)->orderBy('paper_id')->get();
            foreach ($subs as $sub) {
                if ($sub->paper) $papers->add($sub->paper);
            }
        }
        return $papers;
    }
    public static function mt_paperid(int ...$args): Collection
    {
        $papers = Paper::whereIn('id', $args)->get();
        return $papers;
    }
    /**
     * Accept tableのid
     */
    public static function mt_acc_id(int ...$accept_ids): Collection
    {
        $papers = Collection::make();
        $subs = Submit::whereIn('accept_id', $accept_ids)->orderBy('paper_id')->get();
        foreach ($subs as $sub) {
            if ($sub->paper) $papers->add($sub->paper);
        }
        return $papers;
    }
    /**
     * Accept tableのjudge
     */
    public static function mt_acc_judge(int ...$accept_judges): Collection
    {
        $papers = Collection::make();
        $accept_ids = Accept::whereIn('judge', $accept_judges)->pluck("id")->toArray();
        $subs = Submit::whereIn('accept_id', $accept_ids)->orderBy('paper_id')->get();
        foreach ($subs as $sub) {
            if ($sub->paper) $papers->add($sub->paper);
        }
        return $papers;
    }
    /**
     * 当初のcat_id and acc_id
     */
    public static function mt_cat_acc_id(int $catid, int ...$accept_ids): Collection
    {
        $papers = Collection::make();
        $subs = Submit::whereIn('accept_id', $accept_ids)->orderBy('paper_id')->get();
        foreach ($subs as $sub) {
            // 当初のcat_idは、submitのcat_idではなく、paperのcat_id
            if ($sub->paper && $sub->paper->category_id == $catid) $papers->add($sub->paper);
        }
        return $papers;
    }
    /**
     * ファイル無し投稿
     */
    public static function mt_nofile(int ...$args): Collection
    {
        $papers = Collection::make();
        $cols = Paper::whereIn('category_id', $args)->get();
        foreach ($cols as $paper) {
            if ($paper->check_nofile()) $papers->add($paper);
        }
        // $collection = $cols->reject(function ($paper, $key) {
        //     return !$paper->check_nofile();
        // });
        return $papers;
    }
    /**
     * タイトルなし投稿
     */
    public static function mt_notitle(int ...$args): Collection
    {
        $papers = Collection::make();
        $cols = Paper::whereIn('category_id', $args)->get();
        foreach ($cols as $paper) {
            if ($paper->title == null || mb_strlen($paper->title) < 1) $papers->add($paper);
        }
        return $papers;
    }
    /**
     * PDFTextの先頭部分が指定文字列で始まる論文
     * 第2引数以降は、category_idの羅列
     */
    public static function mt_pdftext_startswith(string $startstr, int ...$args): Collection
    {
        $papers = Collection::make();
        $cols = Paper::whereIn('category_id', $args)->get();
        foreach ($cols as $paper) {
            $pdftext = $paper->pdf_file->getPdfText();
            if ($pdftext == null) continue; // PDFがない場合はスキップ
            // PDFのテキストが、指定文字列で始まるかどうか
            // mb_strposは、マルチバイト文字列の位置を取得する
            // 0番目から始まるので、=== 0 でチェックする
            $pos = mb_strpos($pdftext, $startstr);
            if ($pos === 0) {
                $papers->add($paper);
            }
        }
        return $papers;
    }
    /**
     * PDFText（1ページ目の内容）に指定文字列が含まれない論文
     * 第2引数以降は、category_idの羅列
     */
    public static function mt_pdftext_notincluding(string $str, int ...$args): Collection
    {
        $papers = Collection::make();
        $cols = Paper::whereIn('category_id', $args)->get();
        foreach ($cols as $paper) {
            $pdftext = $paper->pdf_file->getPdfText();
            if ($pdftext == null) continue; // PDFがない場合はスキップ
            $pos = mb_strpos($pdftext, $str);
            if ($pos === false) {
                $papers->add($paper);
            }
        }
        return $papers;
    }

    /**
     * UserIDの羅列
     */
    public static function mt_userid(int ...$args): Collection
    {
        $users = User::whereIn('id', $args)->get();
        return $users;
    }
    /**
     * RoleIDの羅列
     */
    public static function mt_roleid(int ...$args): Collection
    {
        $users = Collection::make();
        $roles = Role::whereIn('id', $args)->get();
        foreach ($roles as $role) {
            foreach ($role->users as $u) {
                $users->add($u);
            }
        }
        return $users;
    }
    /**
     * RoleIDの羅列
     */
    public static function mt_roleid_noaccess(int ...$args): Collection
    {
        $users = Collection::make();
        $roles = Role::whereIn('id', $args)->get();
        foreach ($roles as $role) {
            foreach ($role->users as $u) {
                if ($u->last_access() == "---") {
                    $users->add($u);
                }
            }
        }
        return $users;
    }
    /**
     * Bidding未完了がある査読者
     */
    public static function mt_miss_bid(): Collection
    {
        $missing = RevConflict::bidding_status(true); //skip_allfinished=true(すべて完了の人を除く)
        return User::whereIn('id', array_keys($missing))->get();
    }

    /**
     * ZIPまたは対象カテゴリの全担当論文PDFへのアクセス履歴がない査読担当者
     */
    public static function mt_notdownloaded(int $catid): Collection
    {
        // 対象カテゴリの査読割り当てと担当論文のPDFを取得
        $reviews = Review::with('paper:id,pdf_file_id')->where('category_id', $catid)->get();
        $reviewerIds = $reviews->pluck('user_id')->filter()->unique()->values();

        // 対象カテゴリのZIPへのアクセス履歴
        $downus = LogAccess::where(function ($query) use ($catid) {
            $query->where('url', "/review_downzip/{$catid}")
                ->orWhere('url', 'like', "/review_downzip/{$catid}?%");
        })->pluck('uid')->all();

        // 担当者ごとに担当論文のPDF IDを対応付ける
        $reviewerFiles = [];
        foreach ($reviews as $review) {
            if ($review->paper?->pdf_file_id) {
                $reviewerFiles[$review->user_id][$review->paper->pdf_file_id] = true;
            }
        }

        // アクセス済みの担当PDFを除き、未アクセスのPDFを残す
        $logs = LogAccess::whereIn('uid', $reviewerIds)
            ->where('method', 'GET')
            ->where('url', 'like', '/file/%/show%')
            ->cursor();
        foreach ($logs as $log) {
            if (preg_match('~^/file/([0-9]+)/show(?:/[^/?]+)?(?:\?.*)?$~', $log->url, $matches)
                && isset($reviewerFiles[$log->uid][$matches[1]])) {
                unset($reviewerFiles[$log->uid][$matches[1]]);
            }
        }

        // PDFが1件以上あり、すべてにアクセス済みの担当者を追加する
        foreach ($reviewerFiles as $uid => $files) {
            if (count($files) === 0) {
                $downus[] = $uid;
            }
        }

        // ZIPまたは全担当PDFへのアクセスが済んでいない担当者を返す
        return User::whereIn('id', $reviewerIds)->whereNotIn('id', $downus)->get();
    }
    /**
     * 査読未完了
     */
    public static function mt_norev(): Collection
    {
        Review::validateAllRev(); // statusを更新
        $norev_userids = Review::select(["user_id"])
            ->whereNot("status", 2)
            ->groupBy("user_id")
            ->pluck("user_id")
            ->toArray();
        return User::whereIn('id', $norev_userids)->get();
    }
    /**
     * 査読未完了
     */
    public static function mt_norev_cat(int $catid): Collection
    {
        Review::validateAllRev(); // statusを更新
        $norev_userids = Review::select(["user_id"])
            ->whereNot("status", 2)
            ->where('category_id', $catid)
            ->groupBy("user_id")
            ->pluck("user_id")
            ->toArray();
        return User::whereIn('id', $norev_userids)->get();
    }
    /**
     * 査読未完了
     */
    public static function mt_norev_catmeta(int $catid, int $ismeta): Collection
    {
        Review::validateAllRev(); // statusを更新
        $norev_userids = Review::select(["user_id"])
            ->whereNot("status", 2)
            ->where('category_id', $catid)
            ->where('ismeta', $ismeta)
            ->groupBy("user_id")
            ->pluck("user_id")
            ->toArray();
        return User::whereIn('id', $norev_userids)->get();
    }
    /**
     * 「条件付き採録のプライマリ査読者」のように、特定の採択ID（ジャッジ値ではない）の査読者
     */
    public static function mt_primary_of_acc(int ...$accids): Collection
    {
        // submit→review->uid->user
        $subids = Submit::whereIn('accept_id', $accids)->pluck('id')->toArray();
        $revs = Review::whereIn('submit_id', $subids)->where('ismeta', 1)->get();
        $uids = $revs->pluck('user_id')->toArray();
        return User::whereIn('id', $uids)->get();
    }
    /**
     * 特定のPaperIDのプライマリ査読者
     */
    public static function mt_primary_of_paper(int ...$pids): Collection
    {
        // submit→review->uid->user
        $subids = Submit::whereIn('paper_id', $pids)->pluck('id')->toArray();
        $revs = Review::whereIn('submit_id', $subids)->where('ismeta', 1)->get();
        $uids = $revs->pluck('user_id')->toArray();
        return User::whereIn('id', $uids)->get();
    }

    /**
     * 採択論文の著者と共著者（ユーザ単位での送信）
     */
    public static function mt_authors_accepted(...$catids): Collection
    {
        $papers = Collection::make();
        // TODO
        // $subs = Submit::whereIn('category_id', $catids)->whereHas('accept', function ($query) {
        //     $query->where('judge', '>', 0);
        // })->get();
        // foreach ($subs as $sub) {
        //     $papers->add($sub->paper);
        // }
        return $papers;
    }


    /**
     * 著者名未入力（採択分のみ）
     */
    public static function mt_noauthorlist(int $catid): Collection
    {
        $papers = Collection::make();
        $accept_ids = Accept::where('judge', '>', 0)->pluck("id")->toArray();
        $subs = Submit::where('category_id', $catid)->whereIn('accept_id', $accept_ids)->get();
        // info($subs);
        foreach ($subs as $sub) {
            if (strlen($sub->paper->authorlist) < 3) {
                $papers->add($sub->paper);
            }
        }
        return $papers;
    }
    /**
     * 書誌情報（和文アブスト、和文キーワード、英文Title）がない
     * 引数：catids
     * 採択分のみ、ということに注意。投稿時のチェックはPaper.validateBibinfo()で行う。
     */
    public static function mt_nobib(int ...$args): Collection
    {
        // info($koumoku);
        $accPIDs = Submit::with('paper')->whereIn("category_id", $args)->whereHas("accept", function ($query) {
            $query->where("judge", ">", 0);
        })->get()->pluck("paper_id")->toArray();

        $papers = Collection::make();
        $error_ids = [];
        // $cols = Paper::whereIn('category_id', $args)->whereNull("abst")->orWhereNull("keyword")->orWhereNull("etitle")->get();
        foreach ($args as $catid) {
            $koumoku = Paper::mandatory_bibs($catid); // 必要項目は、SKIP_BIBINFOにないもの
            $cols = Paper::whereIn('id', $accPIDs)->where('category_id', $catid)
                ->where(function ($query) use ($koumoku) {
                    foreach ($koumoku as $k => $v) {
                        $query->orWhereNull($k);
                    }
                })->get();
            foreach ($cols as $paper) {
                $papers->add($paper);
                $error_ids[] = $paper->id;
            }
        }
        //エラーについても追加する
        $cols = Paper::whereIn('id', $accPIDs)->whereNotIn('id', $error_ids)->get();
        foreach ($cols as $paper) {
            if (count($paper->validateBibinfo()) > 0) {
                // info($paper->id." ".$paper->title);
                // info($paper->validateBibinfo());
                $papers->add($paper);
            }
        }
        return $papers;
    }
    /**
     * 期日以前にアップされたPDFファイルのまま
     */
    public static function mt_oldfile(int $catid, string $date): Collection
    {
        $subs = Submit::subs_accepted($catid);
        $pid2sub = [];
        foreach ($subs as $sub) {
            $pid2sub[$sub->paper->id] = $sub;
        }
        $files = File::whereIn('paper_id', array_keys($pid2sub))
            ->where('valid', 1)->where('deleted', 0)
            ->where('created_at', '<', $date)->get()->sortByDesc('created_at');
        $papers = Collection::make();
        foreach ($files as $file) {
            $papers->add(Paper::find($file->paper_id));
        }
        return $papers;
    }

    /**
     * 公開予定のVIDEOファイルがある
     */
    public static function mt_hasvideo(int ...$catids): Collection
    {
        $accPIDs = Submit::with('paper')->whereIn("category_id", $catids)->whereHas("accept", function ($query) {
            $query->where("judge", ">", 0);
        })->get()->pluck("paper_id")->toArray();

        $papers = Collection::make();
        // $cols = Paper::whereIn('category_id', $args)->whereNull("abst")->orWhereNull("keyword")->orWhereNull("etitle")->get();
        $cols = Paper::with('video_file')->whereIn('id', $accPIDs)
            ->where(function ($query) {
                $query->whereNotNull("video_file_id");
            })->get();
        foreach ($cols as $paper) {
            $papers->add($paper);
        }
        return $papers;
    }

    /**
     * 査読評価項目がN以上の論文
     * 論文誌への推薦 metasuisenjournal >= 2 の場合、
     * review_score(1, 'metasuisenjournal', '>=', 2) とする。
     * 注：現在は、1つでも条件にあうスコアがあれば、含まれる。平均値で絞り込む場合は、別途実装が必要。その場合は、$revid_scoreval と$revid_paperidを使って,paper毎の平均スコアを計算する。
     */
    public static function mt_review_score(int $catid, string $name, string $cop, int $score): Collection
    {
        // catidは、reviewを絞り込むため。

        $vp = Viewpoint::where("name", $name/*"metasuisenjournal"*/)->first();
        $revid_scoreval = Score::where('viewpoint_id', $vp->id)->where('value', $cop, $score)->pluck('value', 'review_id')->toArray();

        // まず、scoresから、該当するreview_idを取得する。
        $revid_paperid = Review::whereIn('id', array_keys($revid_scoreval))->where('category_id', $catid)->pluck('paper_id', 'id')->toArray();

        // そのpaper_idから、paperを取得する。
        $papers = Paper::whereIn('id', array_values($revid_paperid))->get();
        $array_papers = [];
        foreach ($papers as $paper) {
            $array_papers[] = $paper;
        }
        return Collection::make($array_papers);
    }
    /**
     * 【採択のみ】査読評価項目がN以上の論文
     * 論文誌への推薦 metasuisenjournal >= 2 の場合、
     * review_score(1, 'metasuisenjournal', '>=', 2) とする。
     * 注：現在は、1つでも条件にあうスコアがあれば、含まれる。平均値で絞り込む場合は、別途実装が必要。その場合は、$revid_scoreval と$revid_paperidを使って,paper毎の平均スコアを計算する。
     */
    public static function mt_review_score_accept(int $catid, string $name, string $cop, int $score): Collection
    {
        $accepted_pids = Submit::with('paper')->where("category_id", $catid)->whereHas("accept", function ($query) {
            $query->where("judge", ">", 0);
        })->get()->pluck("paper_id")->toArray();
        // catidは、reviewを絞り込むため。

        $vp = Viewpoint::where("name", $name/*"metasuisenjournal"*/)->first();
        $revid_scoreval = Score::where('viewpoint_id', $vp->id)->where('value', $cop, $score)->pluck('value', 'review_id')->toArray();

        // まず、scoresから、該当するreview_idを取得する。
        $revid_paperid = Review::whereIn('id', array_keys($revid_scoreval))->where('category_id', $catid)->pluck('paper_id', 'id')->toArray();

        // そのpaper_idから、paperを取得する。
        $papers = Paper::whereIn('id', array_values($revid_paperid))->whereIn('id', $accepted_pids)->get();
        $array_papers = [];
        foreach ($papers as $paper) {
            $array_papers[] = $paper;
        }
        return Collection::make($array_papers);
    }

    /**
     * catids のいずれかでアクセプトされ、まだnameのアンケートに回答していないPaper
     * （投稿時のカテゴリと、採択カテゴリが異なっている場合は、含まれないので、mt_noenqans_submitを使用する）
     */
    public static function mt_noenqans(string $name, int ...$catids): Collection
    {
        // 当初投稿時のcategory_idで絞り込む
        $target_paperids = Paper::whereIn('category_id', $catids)->whereNull('deleted_at')->pluck('id')->toArray();
        $enqitm = EnqueteItem::where("name", $name)->first();
        // valuestr が null または空文字（未入力のまま作成されたレコード）は回答済みとみなさない
        $exist_enqansers_pid = EnqueteAnswer::where('enquete_item_id', $enqitm->id)->whereNotNull('valuestr')->where('valuestr', '!=', '')->pluck('paper_id')->toArray();

        $noenqansPIDs = Submit::with('paper')->whereIn("category_id", $catids)->whereHas("accept", function ($query) {
            $query->where("judge", ">", 0);
        })->whereNotIn('paper_id', $exist_enqansers_pid)->get()->pluck("paper_id")->toArray();

        $papers = Paper::whereIn('id', $noenqansPIDs)->whereIn("id", $target_paperids)->get();
        $array_papers = [];
        foreach ($papers as $paper) {
            $array_papers[] = $paper;
        }
        return Collection::make($array_papers);
    }
    /**
     * catids のいずれかでアクセプトされ、まだnameのアンケートに回答していないPaper
     * （投稿時のカテゴリを指定）
     */
    public static function mt_noenqans_submit(string $name, int ...$catids): Collection
    {
        // 当初投稿時のcategory_idで絞り込む
        $target_paperids = Paper::whereIn('category_id', $catids)->whereNull('deleted_at')->pluck('id')->toArray();
        $enqitm = EnqueteItem::where("name", $name)->first();
        // valuestr が null または空文字（未入力のまま作成されたレコード）は回答済みとみなさない
        $exist_enqansers_pid = EnqueteAnswer::where('enquete_item_id', $enqitm->id)->whereNotNull('valuestr')->where('valuestr', '!=', '')->pluck('paper_id')->toArray();
        $noenqansPIDs = Submit::with('paper')->whereIn("paper_id", $target_paperids)->whereHas("accept", function ($query) {
            $query->where("judge", ">", 0);
        })->whereNotIn('paper_id', $exist_enqansers_pid)->get()->pluck("paper_id")->toArray();
        $papers = Paper::whereIn('id', $noenqansPIDs)->whereIn("id", $target_paperids)->get();
        $array_papers = [];
        foreach ($papers as $paper) {
            $array_papers[] = $paper;
        }
        return Collection::make($array_papers);
    }
    /**
     * 参加登録ベース（regists.valid=1）で、アンケート未回答のUserIDを返す
     */
    public static function mt_reg_user_noenqans(string $name): Collection
    {
        $enqitm = EnqueteItem::where("name", $name)->first();
        // valuestr が null または空文字（未入力のまま作成されたレコード）は回答済みとみなさない
        $exist_enqansers_uid = EnqueteAnswer::where('enquete_item_id', $enqitm->id)->whereNotNull('valuestr')->where('valuestr', '!=', '')->pluck('user_id')->toArray();
        $noenqansUIDs = Regist::where('valid', 1)->whereNotIn('user_id', $exist_enqansers_uid)->pluck('user_id')->toArray();
        $users = User::whereIn('id', $noenqansUIDs)->get();
        // $array_users = [];
        // foreach ($users as $user) {
        //     $array_users[] = $user;
        // }
        return $users;
    }
    /**
     * 参加登録Validで、指定したアンケート回答がtextの人を返す
     * $include が false の場合は、指定した回答をしていない人を返す
     */
    public static function mt_reg_user_enqans(string $enqname, string $enqans_text, bool $include = true): Collection
    {
        $enqitm = EnqueteItem::where("name", $enqname)->first();
        $exist_enqansers_uid = EnqueteAnswer::where('enquete_item_id', $enqitm->id)->where('valuestr', $enqans_text)->pluck('user_id')->toArray();
        if ($include) {
            $uids = Regist::where('valid', 1)->whereIn('user_id', $exist_enqansers_uid)->pluck('user_id')->toArray();
        } else {
            $uids = Regist::where('valid', 1)->whereNotIn('user_id', $exist_enqansers_uid)->pluck('user_id')->toArray();
        }
        return Collection::make(User::whereIn('id', $uids)->get());
    }

    /**
     * AltPDFのアンケート回答と、PDF提出の不一致
     */
    public static function mt_altpdf_inconsistent(array $catids, string $enqname = "30sec_presen", string $enqans_yes = "希望する"): Collection
    {
        // アンケート回答と、PDF提出を、それぞれ取得する。
        // まず、アンケート回答を取得
        $enqitm = EnqueteItem::where("name", $enqname)->first();
        $enqanswers_pid = EnqueteAnswer::where('enquete_item_id', $enqitm->id)->get()->where('valuestr', $enqans_yes)->pluck('paper_id')->toArray();

        //AltPDF提出
        $accPIDs = Submit::with('paper')->whereIn("category_id", $catids)->whereHas("accept", function ($query) {
            $query->where("judge", ">", 0);
        })->get()->pluck("paper_id")->toArray();
        $altpdf_pids = Paper::whereIn('id', $accPIDs)->whereNotNull('altpdf_file_id')->whereNull('deleted_at')->pluck('id')->toArray();

        // enqanswers_pid と、altpdf_pids の差分をとる
        $nofile = array_diff($enqanswers_pid, $altpdf_pids);
        $noenq = array_diff($altpdf_pids, $enqanswers_pid);
        $both = array_merge($nofile, $noenq);
        // return ["enq"=> $enqanswers_pid, "file"=>$altpdf_pids, "nofile"=>$nofile,"noenq"=>$noenq, "both"=>$both];

        $papers = Paper::whereIn('id', $both)->get();
        $array_papers = [];
        foreach ($papers as $paper) {
            $array_papers[] = $paper;
        }
        return Collection::make($array_papers);
    }

    /**
     * 登録ユーザ全員 引数を省略すると有効ユーザ、0を指定すると無効ユーザ
     */
    public static function mt_reg_user_valid(int $valid = 1): Collection
    {
        $uids = Regist::where('valid', $valid)->pluck('user_id')->toArray();
        return Collection::make(User::whereIn('id', $uids)->get());
    }

    /**
     * 採択発表者で未登録のPaper
     */
    public static function mt_noreg(int ...$catids): Collection
    {
        return Regist::noreg(...$catids);
    }

    /** 
     * 採択発表者で、ページ数が規定に沿っていないPaper
     * ページ数規定とは、Category.pdf_page_min 以上、Category.pdf_page_max 以下のページ数を指す。
     */
    public static function mt_pdf_pageerror(int ...$catids): Collection
    {
        $array_papers = [];
        foreach ($catids as $catid) {
            $cat = Category::find($catid);
            if (!$cat) {
                continue;
            }
            // catid で採択済みのPaperの、pdf_file_id を、File から集める
            $subs_accepted = Submit::subs_accepted($catid);
            $file_ids = $subs_accepted->pluck('paper_id', 'Paper.pdf_file_id')->toArray();
            $files = File::whereIn('id', array_keys($file_ids))->get();
            foreach ($files as $file) {
                if ($file->pagenum < $cat->pdf_page_min || $file->pagenum > $cat->pdf_page_max) {
                    $array_papers[] = Paper::find($file_ids[$file->id]);
                }
            }
        }
        return Collection::make($array_papers);
    }
}
