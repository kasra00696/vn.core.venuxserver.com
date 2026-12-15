<?php
if (!defined('VENUX_CORE')) exit;
require_once __DIR__ . '/admin_totp.php';

function coreValidPassword(mixed $value): bool
{
    return is_string($value) && mb_strlen($value) >= 6 && strlen($value) <= 72 && !str_contains($value, "\0");
}

function coreUserFactor(PDO $pdo, int $user): ?array
{
    $query = $pdo->prepare('SELECT secret,last_step FROM core_user_factors WHERE user_id=?');
    $query->execute([$user]);
    return $query->fetch() ?: null;
}

function coreAcceptFactor(PDO $pdo, int $id, array $factor, mixed $otp): bool
{
    $step = is_string($otp) ? coreTotpStep($factor['secret'],$otp) : null;
    if ($step===null) return false;
    $use = $pdo->prepare('UPDATE core_user_factors SET last_step=? WHERE user_id=? AND last_step<?');
    $use->execute([$step,$id,$step]);
    return $use->rowCount()===1;
}

function coreChangeFactor(PDO $pdo, int $id, string $hash, array $data): string
{
    $current = coreUserFactor($pdo,$id);
    $otp = $data['otp'] ?? '';
    if ($data['action']==='enable_factor') {
        $setup = $_SESSION['core_factor_setup'] ?? [];
        if ($current || ($setup['hash'] ?? '')!==$hash || $setup['until']<time() || !is_string($otp)
            || ($step=coreTotpStep($setup['secret'],$otp))===null) {
            throw new DomainException('کد برنامه یا زمان راه‌اندازی معتبر نیست.');
        }
        $pdo->prepare('INSERT INTO core_user_factors(user_id,secret,last_step) VALUES (?,?,?)')
            ->execute([$id,$setup['secret'],$step]);
    } else {
        if (!$current || !coreAcceptFactor($pdo,$id,$current,$otp)) throw new DomainException('کد تازهٔ برنامه را وارد کنید.');
        $pdo->prepare('DELETE FROM core_user_factors WHERE user_id=?')->execute([$id]);
    }
    unset($_SESSION['core_factor_setup']);
    revokeCoreUserTokens($pdo,$id);
    invalidateCorePasswordResets($pdo,$id);
    $fresh = createCoreBrowserSession($pdo,$id);
    logUserActivity($pdo,$id,$data['action'],'success');
    $pdo->commit();
    setCoreBrowserSessionCookie($fresh);
    return 'تنظیم ورود دومرحله‌ای ذخیره و نشست‌های دیگر بسته شد.';
}
