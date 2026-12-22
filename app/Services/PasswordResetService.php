<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use MongoDB\BSON\UTCDateTime;

/**
 * Forgot-password flow.
 *  - token: 32 random bytes, e-mailed once; only its SHA-256 is stored
 *  - expires after security.reset_token_minutes (a TTL index also deletes
 *    expired tokens); single use
 *  - the same response is returned whether or not the account exists
 */
final class PasswordResetService
{
    public function request(string $slug, string $email): void
    {
        $db = Database::instance();
        $tenant = $db->findOne('tenants', ['slug' => mb_strtolower(trim($slug)), 'status' => 'active'], ['projection' => ['name' => 1]]);
        $user = $tenant ? $db->findOne('users', ['tenantId' => $tenant['_id'], 'email' => mb_strtolower(trim($email)), 'status' => 'active'],
            ['projection' => ['name' => 1, 'email' => 1]]) : null;
        if (!$user) {
            return;                                   // no enumeration
        }

        $recent = $db->count('passwordResets', ['tenantId' => $tenant['_id'], 'userId' => $user['_id'],
            'createdAt' => ['$gt' => new UTCDateTime((time() - 15 * 60) * 1000)]]);
        if ($recent >= 3) {
            return;                                   // silently rate-limited
        }

        $token = bin2hex(random_bytes(32));
        $minutes = (int)Config::get('security.reset_token_minutes');
        $db->transaction(function (Database $db) use ($tenant, $user, $token, $minutes) {
            // a new link invalidates every earlier unused link
            $db->updateMany('passwordResets', ['tenantId' => $tenant['_id'], 'userId' => $user['_id'], 'usedAt' => null],
                ['$set' => ['usedAt' => Database::now()]]);
            $db->insertOne('passwordResets', [
                'tenantId'  => $tenant['_id'], 'userId' => $user['_id'], 'tokenHash' => hash('sha256', $token),
                'expiresAt' => new UTCDateTime((time() + $minutes * 60) * 1000), 'usedAt' => null, 'createdAt' => Database::now(),
            ]);
        });

        $link = rtrim(Config::get('app.url'), '/') . '/reset-password?token=' . $token;
        \App\Core\Mailer::send($user['email'], 'Reset your EnterpriseHub password', <<<TXT
            Hello {$user['name']},

            We received a request to reset your password for {$tenant['name']} on EnterpriseHub.

            Open this link to choose a new password (valid for $minutes minutes, single use):
            $link

            If you did not request this, you can ignore this e-mail; your password will not change.
            TXT);
        ActivityLogger::write($tenant['_id'], 'user', $user['_id'], 'auth.reset_requested', 'Password reset requested', null, null, $user['name']);
    }

    public function reset(string $token, string $newPassword): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw HttpException::badRequest('This reset link is invalid or has expired.');
        }
        Database::instance()->transaction(function (Database $db) use ($token, $newPassword) {
            // claim the token atomically: only one request can flip usedAt from null
            $row = $db->findOneAndUpdate('passwordResets',
                ['tokenHash' => hash('sha256', $token), 'usedAt' => null, 'expiresAt' => ['$gt' => Database::now()]],
                ['$set' => ['usedAt' => Database::now()]]);
            if (!$row) {
                throw HttpException::badRequest('This reset link is invalid or has expired.');
            }
            $user = $db->findOne('users', ['_id' => $row['userId'], 'tenantId' => $row['tenantId']], ['projection' => ['email' => 1, 'name' => 1]])
                ?? throw HttpException::badRequest('This reset link is invalid or has expired.');
            $db->updateOne('users', ['_id' => $row['userId'], 'tenantId' => $row['tenantId']],
                ['$set' => ['passwordHash' => password_hash($newPassword, PASSWORD_DEFAULT)]]);
            $db->updateMany('passwordResets', ['tenantId' => $row['tenantId'], 'userId' => $row['userId'], 'usedAt' => null],
                ['$set' => ['usedAt' => Database::now()]]);
            // clear any lock-out so the user can sign in immediately
            $db->deleteMany('loginAttempts', ['email' => $user['email'], 'success' => false]);
            ActivityLogger::write($row['tenantId'], 'user', $row['userId'], 'auth.password_reset', 'Password reset via e-mail link', null, null, $user['name']);
        });
    }
}
