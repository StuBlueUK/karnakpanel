<?php
declare(strict_types=1);
/**
 * Directory passwords — HTTP Basic Auth for a folder on a site
 * (cPanel's "Directory Privacy"). Rows live in dir_auth / dir_auth_users;
 * scripts/dir-auth.sh renders the OLS realm + context into the vhost.
 */
class DirPasswordController extends Controller {
    private const PAGE = '/directory-passwords';

    public function index(): void {
        Auth::requireLogin();
        $u = Auth::user();
        $scope = $u['role'] === 'admin' ? null : (int)$u['id'];
        $domains = DomainModel::rewriteRows($scope);
        try {
            $dirs = DirAuthModel::listFor($scope);
            $users = DirAuthModel::usersGrouped(array_map(fn($d) => (int)$d['id'], $dirs));
        } catch (Throwable $e) {
            // pre-migration box (table missing): show the page, not a 500
            Helpers::flash('err', 'Directory passwords need the panel update (migration 069).');
            $dirs = [];
            $users = [];
        }
        $this->view('directory_passwords', compact('domains', 'dirs', 'users', 'u'));
    }

    public function create(): void {
        Auth::requireLogin();
        if (!Helpers::checkCsrf()) { Helpers::flash('err', 'Bad CSRF'); Helpers::redirect(self::PAGE); }
        $u = Auth::user();
        $d = $this->site((int)($_POST['domain_id'] ?? 0), $u);
        if (!$d) { Helpers::flash('err', 'Domain not found'); Helpers::redirect(self::PAGE); }
        $path = DirAuth::path((string)($_POST['path'] ?? ''));
        if ($path === null) {
            Helpers::flash('err', 'Path must be relative to the site root, e.g. /members (letters, digits, . _ - /)');
            Helpers::redirect(self::PAGE);
        }
        $user = trim((string)($_POST['username'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');
        $label = trim((string)($_POST['label'] ?? ''));
        if ($label === '') $label = 'Protected area';
        if (!DirAuth::user($user)) { Helpers::flash('err', 'Login name: letters, digits and . _ @ - (max 64)'); Helpers::redirect(self::PAGE); }
        if (!DirAuth::passOk($pass)) { Helpers::flash('err', 'Password must be ' . DirAuth::MIN_PASS . '+ characters'); Helpers::redirect(self::PAGE); }
        if (!DirAuth::label($label)) { Helpers::flash('err', 'Label: letters, digits, spaces and . _ - only'); Helpers::redirect(self::PAGE); }
        if (DirAuthModel::existsForDomain((int)$d['id'], $path)) {
            Helpers::flash('err', $d['domain'] . $path . ' is already protected — add the login from its card below');
            Helpers::redirect(self::PAGE);
        }
        if (DirAuth::target((string)$d['docroot'], $path) === null) {
            Helpers::flash('err', 'That folder does not exist under the site root (or it points outside it)');
            Helpers::redirect(self::PAGE);
        }
        $authId = 0;
        try {
            $authId = DirAuthModel::create((int)$d['id'], $path, $label);
            DirAuthModel::upsertUser($authId, $user, DirAuth::hash($pass));
        } catch (Throwable $e) {
            if ($authId > 0) DirAuthModel::delete($authId);
            Helpers::flash('err', 'Not created: ' . $e->getMessage());
            Helpers::redirect(self::PAGE);
        }
        $r = ServiceManager::run('dir-auth.sh', [(string)$d['domain']], 60);
        if (($r['code'] ?? 1) !== 0) {
            DirAuthModel::delete($authId);
            ServiceManager::run('dir-auth.sh', [(string)$d['domain']], 60);
            Helpers::flash('err', 'Not applied: ' . trim((string)($r['out'] ?? '')));
            Helpers::redirect(self::PAGE);
        }
        Helpers::flash('ok', 'Password protection added: ' . $d['domain'] . $path . ($path === '/' ? ' (whole site)' : ''));
        Helpers::redirect(self::PAGE);
    }

    public function addUser(): void {
        Auth::requireLogin();
        if (!Helpers::checkCsrf()) { Helpers::flash('err', 'Bad CSRF'); Helpers::redirect(self::PAGE); }
        $u = Auth::user();
        $row = $this->ownedRow((int)($_POST['auth_id'] ?? 0), $u);
        if (!$row) { Helpers::flash('err', 'Protected folder not found'); Helpers::redirect(self::PAGE); }
        $user = trim((string)($_POST['username'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');
        if (!DirAuth::user($user)) { Helpers::flash('err', 'Login name: letters, digits and . _ @ - (max 64)'); Helpers::redirect(self::PAGE); }
        if (!DirAuth::passOk($pass)) { Helpers::flash('err', 'Password must be ' . DirAuth::MIN_PASS . '+ characters'); Helpers::redirect(self::PAGE); }
        $prev = DirAuthModel::findUserByName((int)$row['id'], $user);
        try {
            DirAuthModel::upsertUser((int)$row['id'], $user, DirAuth::hash($pass));
        } catch (Throwable $e) {
            Helpers::flash('err', 'Not saved: ' . $e->getMessage());
            Helpers::redirect(self::PAGE);
        }
        $r = ServiceManager::run('dir-auth.sh', [(string)$row['domain']], 60);
        if (($r['code'] ?? 1) !== 0) {
            // put the previous state back: never leave a login the panel can't apply
            if ($prev) DirAuthModel::upsertUser((int)$row['id'], $user, (string)$prev['pass_hash']);
            else {
                $new = DirAuthModel::findUserByName((int)$row['id'], $user);
                if ($new) DirAuthModel::deleteUser((int)$new['id']);
            }
            ServiceManager::run('dir-auth.sh', [(string)$row['domain']], 60);
            Helpers::flash('err', 'Not applied: ' . trim((string)($r['out'] ?? '')));
            Helpers::redirect(self::PAGE);
        }
        Helpers::flash('ok', ($prev ? 'Password updated' : 'Login added') . ": $user for {$row['domain']}{$row['path']}");
        Helpers::redirect(self::PAGE);
    }

    public function removeUser(): void {
        Auth::requireLogin();
        if (!Helpers::checkCsrf()) { Helpers::flash('err', 'Bad CSRF'); Helpers::redirect(self::PAGE); }
        $u = Auth::user();
        $login = DirAuthModel::findUser((int)($_POST['id'] ?? 0));
        if (!$login || ($u['role'] !== 'admin' && (int)$login['user_id'] !== (int)$u['id'])) {
            Helpers::flash('err', 'Login not found'); Helpers::redirect(self::PAGE);
        }
        $authId = (int)$login['auth_id'];
        $domain = (string)$login['domain'];
        $last = DirAuthModel::userCount($authId) <= 1;
        DirAuthModel::deleteUser((int)$login['id']);
        if ($last) DirAuthModel::delete($authId);
        $r = ServiceManager::run('dir-auth.sh', [$domain], 60);
        if (($r['code'] ?? 1) !== 0) Helpers::flash('err', 'Removed, but applying failed: ' . trim((string)($r['out'] ?? '')));
        else Helpers::flash('ok', $last
            ? 'Login removed — that was the last one, so the folder is public again'
            : "Login {$login['username']} removed from {$login['domain']}{$login['path']}");
        Helpers::redirect(self::PAGE);
    }

    public function remove(): void {
        Auth::requireLogin();
        if (!Helpers::checkCsrf()) { Helpers::flash('err', 'Bad CSRF'); Helpers::redirect(self::PAGE); }
        $u = Auth::user();
        $row = $this->ownedRow((int)($_POST['auth_id'] ?? 0), $u);
        if (!$row) { Helpers::flash('err', 'Protected folder not found'); Helpers::redirect(self::PAGE); }
        DirAuthModel::delete((int)$row['id']);
        $r = ServiceManager::run('dir-auth.sh', [(string)$row['domain']], 60);
        if (($r['code'] ?? 1) !== 0) Helpers::flash('err', 'Removed, but applying failed: ' . trim((string)($r['out'] ?? '')));
        else Helpers::flash('ok', 'Password protection removed: ' . $row['domain'] . $row['path']);
        Helpers::redirect(self::PAGE);
    }

    /** the domain row when the caller may manage it
     *  @param array<string,mixed> $u
     *  @return array<string,mixed>|null */
    private function site(int $id, array $u): ?array {
        $d = DomainModel::find($id);
        if (!$d || ($u['role'] !== 'admin' && (int)$d['user_id'] !== (int)$u['id'])) return null;
        return $d;
    }

    /** the protected folder when the caller may manage it
     *  @param array<string,mixed> $u
     *  @return array<string,mixed>|null */
    private function ownedRow(int $id, array $u): ?array {
        $row = DirAuthModel::find($id);
        if (!$row || ($u['role'] !== 'admin' && (int)$row['user_id'] !== (int)$u['id'])) return null;
        return $row;
    }
}
