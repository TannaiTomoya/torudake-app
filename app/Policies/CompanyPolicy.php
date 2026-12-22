<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CompanyPolicy
{
    /**
     * 秘密の質問の答えをまだ決めていない人は、会社のメンバーかの確認（member。EnsureCompanyMember が使う）以外をすべて拒む
     * （docs/02 §5）。Livewire のアクションにはルートのミドルウェアがかからないので、ここで確かめる。
     */
    public function before(User $user, string $ability): ?bool
    {
        return ! $user->hasSecurityAnswer() && $ability !== 'member' ? false : null;
    }

    public function member(User $user, Company $company): bool
    {
        return $this->activeMembership($user, $company) !== null;
    }

    public function manageSlack(User $user, Company $company): bool
    {
        return $this->canManageBoard($user, $company, [Role::Owner]);
    }

    public function manageTasks(User $user, Company $company): bool
    {
        return $this->canManageBoard($user, $company, [Role::Owner, Role::Admin, Role::Editor]);
    }

    public function manageAccountingTasks(User $user, Company $company): bool
    {
        // 仕訳の処理中に役割が変わった場合も、以前の読み取り結果で経理カードを更新しない。
        return $this->canManageBoard($user, $company, [Role::Owner, Role::Editor], lock: DB::transactionLevel() > 0);
    }

    /** @param list<Role> $roles */
    private function canManageBoard(User $user, Company $company, array $roles, bool $lock = false): bool
    {
        $membership = $lock
            ? $company->memberships()->where('user_id', $user->id)->whereNull('disabled_at')->lockForUpdate()->first()
            : $this->activeMembership($user, $company);

        return $user->hasVerifiedEmail()
            && $membership !== null
            && ! $membership->submit_only
            && in_array($membership->role, $roles, true);
    }

    public function viewHome(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return true;
    }

    /**
     * 送る画面を開く。
     */
    public function viewSubmit(User $user, Company $company): bool
    {
        return $this->canSubmit($user, $company);
    }

    /**
     * 写真を選ぶ・送る。
     */
    public function submit(User $user, Company $company): bool
    {
        return $this->canSubmit($user, $company);
    }

    public function viewSources(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return true;
    }

    public function viewSource(User $user, Company $company, ?int $submittedByUserId = null): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null) {
            return false;
        }

        if ($membership->submit_only) {
            return $submittedByUserId !== null && $submittedByUserId === $user->id;
        }

        return true;
    }

    public function editDraft(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canEditDraft();
    }

    public function exportExcel(User $user, Company $company): bool
    {
        return $this->viewSources($user, $company);
    }

    public function viewLive(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canViewLiveAndAi();
    }

    public function viewAi(User $user, Company $company): bool
    {
        return $this->viewLive($user, $company);
    }

    public function exportTrainingData(User $user, Company $company): bool
    {
        return $this->viewLive($user, $company);
    }

    public function viewOwner(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canViewOwner();
    }

    public function importReports(User $user, Company $company): bool
    {
        return $this->viewOwner($user, $company);
    }

    public function returnToBookkeeper(User $user, Company $company): bool
    {
        return $this->viewOwner($user, $company);
    }

    public function enterBankBalance(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canEnterBankBalance();
    }

    public function viewTrialBalance(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canViewTrialBalance();
    }

    public function enterOpeningEntry(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canEnterOpeningEntry();
    }

    public function manageSettings(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canManageSettings();
    }

    /** 取引先への依存の知らせの割合を変える（#75）。owner だけ */
    public function manageConcentrationAlert(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canManageConcentrationAlert();
    }

    /**
     * 入金と支払いの予定（#67）。見る・入れる・直す・済みにする・取り消す・取引先の操作は同じ判定。owner・editor だけ。
     * 社長の画面の「入金の遅れ」も、これが通る人にだけ出す（admin には出さない）。
     */
    public function manageSchedules(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canManageSchedules();
    }

    /**
     * 資金繰り表（#68）。見るだけ。owner・editor だけ。
     * 社長の画面の「残高が0円を下回る見込み」も、これが通る人にだけ出す（admin には出さない）。
     */
    public function viewCashFlow(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canViewCashFlow();
    }

    /**
     * 分類のルール（#69）。見る・足す・直す・消す・並べ替え・候補から採用。owner・editor だけ。
     */
    public function manageCategoryRules(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null || $membership->submit_only) {
            return false;
        }

        return $membership->role->canManageCategoryRules();
    }

    private function canSubmit(User $user, Company $company): bool
    {
        $membership = $this->activeMembership($user, $company);

        if ($membership === null) {
            return false;
        }

        if ($membership->submit_only) {
            return true;
        }

        return $membership->role->canSubmit();
    }

    private function activeMembership(User $user, Company $company): ?Membership
    {
        return $user->activeMembershipFor($company);
    }
}
