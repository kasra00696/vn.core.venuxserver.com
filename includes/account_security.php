<?php

if (!defined('VENUX_CORE')) {
    exit;
}

require_once __DIR__ . '/client_auth.php';

function sendCoreContactCode(PDO $pdo, array $account, string $field, string $destination, string $code): bool
{
    require_once __DIR__ . '/../modules/password_reset/service.php';
    $account[$field] = $destination;
    if ($field === 'email') {
        return sendPasswordResetEmail($pdo, $account, $code, 5, true)['success'];
    }

    if (!VenuxModuleManager::isModuleEnabled('sms_kavenegar')) {
        return false;
    }
    require_once __DIR__ . '/kavenegar.php';
    $template = getSystemSetting($pdo, 'password_reset_sms_lookup_template', 'verify');
    return sendKavenegarLookup($pdo, $destination, $template, $code, null, null, (int)$account['id'])['success'];
}

function coreAccountWrite(PDO $pdo, array $user, array $data): string
{
    $id = (int)$user['id'];
    $action = $data['action'] ?? '';
    $hash = coreBrowserSessionHash();
    if ($hash === null || !reserveCoreAttempt($pdo, 'account-write', (string)$id, 20, 600)) {
        throw new DomainException('فعلاً امکان انجام این درخواست نیست. کمی بعد دوباره تلاش کنید.');
    }

    $pdo->beginTransaction();
    try {
        $lookup = $pdo->prepare("SELECT * FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $lookup->execute([$id]);
        $account = $lookup->fetch();
        $session = $pdo->prepare('SELECT 1 FROM user_browser_sessions WHERE session_hash = ? AND user_id = ? AND expires_at > NOW() FOR UPDATE');
        $session->execute([$hash, $id]);
        if (!$account || !$session->fetchColumn()) {
            throw new DomainException('نشست به پایان رسیده است. دوباره وارد شوید.');
        }

        if ($action === 'verify_contact') {
            $pending = $_SESSION['core_contact'] ?? [];
            $code = is_string($data['code'] ?? null) ? coreAsciiDigits(trim($data['code'])) : '';
            $field = $pending['field'] ?? '';
            if (($pending['id'] ?? null) !== $id || ($pending['session'] ?? null) !== $hash
                || ($pending['expires'] ?? 0) <= time() || !in_array($field, ['email', 'phone'], true)
                || $pending['original'] !== $account[$field]
                || !hash_equals($pending['proof'], hash('sha256', $account['password_hash']))) {
                unset($_SESSION['core_contact']);
                throw new DomainException('درخواست تأیید منقضی شده است. دوباره کد بگیرید.');
            }
            $_SESSION['core_contact']['attempts']++;
            if (!hash_equals($pending['digest'], hash_hmac('sha256', $code, $pending['salt']))) {
                if ($_SESSION['core_contact']['attempts'] >= 5) {
                    unset($_SESSION['core_contact']);
                }
                throw new DomainException('کد تأیید نادرست است.');
            }
            $pdo->prepare("UPDATE users SET {$field} = ?, {$field}_verified_at = NOW() WHERE id = ?")
                ->execute([$pending['destination'], $id]);
            queueSsoEvent($pdo,$id,'user.updated');
            invalidateCorePasswordResets($pdo, $id);
            logUserActivity($pdo, $id, 'contact_verified', 'success', 'راه تماس حساب تأیید شد.');
            $pdo->commit();
            unset($_SESSION['core_contact']);
            return 'راه تماس تأیید و ذخیره شد.';
        }

        $password = $data['password'] ?? '';
        if (!is_string($password) || !password_verify($password, $account['password_hash'])) {
            throw new DomainException('رمز فعلی نادرست است.');
        }

        if ($action === 'recovery_codes') {
            $factor = coreUserFactor($pdo,$id);
            if (!$factor || !coreAcceptFactor($pdo,$id,$factor,$data['otp'] ?? '')) {
                throw new DomainException('کد تأیید تازه وارد کنید.');
            }
            $codes = issueRecoveryCodes($pdo,$id);
            logUserActivity($pdo,$id,'recovery_codes_created');
            $pdo->commit();
            $_SESSION['backup_codes'] = ['browser'=>$hash,'until'=>time()+60,'codes'=>$codes];
            return 'کدهای تازه را در محل امنی نگه دارید. کدهای قبلی باطل شدند.';
        }
        if (in_array($action,['enable_factor','disable_factor'],true)) {
            return coreChangeFactor($pdo,$id,$hash,$data);
        }
        if ($action === 'change_password') {
            $newPassword = $data['new_password'] ?? '';
            if (!coreValidPassword($newPassword) || $newPassword !== ($data['repeat_password'] ?? null)) {
                throw new DomainException('رمز جدید و تکرار آن را بررسی کنید.');
            }
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($newPassword, PASSWORD_BCRYPT), $id]);
            queueSsoEvent($pdo,$id,'user.password_changed');
            revokeCoreUserTokens($pdo, $id);
            invalidateCorePasswordResets($pdo, $id);
            $fresh = createCoreBrowserSession($pdo, $id);
            logUserActivity($pdo, $id, 'password_change', 'success', 'رمز توسط صاحب حساب تغییر کرد.');
            $pdo->commit();
            setCoreBrowserSessionCookie($fresh);
            unset($_SESSION['core_contact']);
            return 'رمز تغییر کرد و نشست‌های دیگر بسته شدند.';
        }

        $field = $data['field'] ?? '';
        $destination = $data['destination'] ?? '';
        if ($action !== 'request_contact' || !in_array($field, ['email', 'phone'], true) || !is_string($destination)) {
            throw new DomainException('درخواست تغییر اطلاعات تماس معتبر نیست.');
        }
        $destination = $field === 'phone' ? corePhone($destination) : trim($destination);
        if ($field === 'phone' ? !preg_match('/^09[0-9]{9}$/D', $destination)
            : (strlen($destination) > 191 || !filter_var($destination, FILTER_VALIDATE_EMAIL))) {
            throw new DomainException('شماره یا آدرس ایمیل معتبر وارد کنید.');
        }

        $check = $pdo->prepare("SELECT 1 FROM users WHERE {$field} = ? AND id <> ? LIMIT 1");
        $check->execute([$destination, $id]);
        if ($check->fetchColumn()) {
            throw new DomainException('این راه تماس در دسترس نیست.');
        }
        $pdo->commit();

        if (!reserveCoreAttempt($pdo, 'contact-delivery', (string)$id, 5, 600)) {
            throw new DomainException('کمی بعد برای دریافت کد تازه تلاش کنید.');
        }
        $code = (string)random_int(100000, 999999);
        if (!sendCoreContactCode($pdo, $account, $field, $destination, $code)) {
            throw new DomainException('ارسال کد انجام نشد. راه تماس یا وضعیت سرویس را بررسی کنید.');
        }
        $salt = bin2hex(random_bytes(16));
        $_SESSION['core_contact'] = [
            'id' => $id,
            'session' => $hash,
            'field' => $field,
            'destination' => $destination,
            'original' => $account[$field],
            'proof' => hash('sha256', $account['password_hash']),
            'expires' => time() + 300,
            'attempts' => 0,
            'salt' => $salt,
            'digest' => hash_hmac('sha256', $code, $salt),
        ];
        return 'کد تأیید ارسال شد.';
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
