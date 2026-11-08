<?php

namespace App\Support;

enum TestFailure: string
{
    case FolderMissing = 'folder_missing';
    case LoginFailed = 'login_failed';
    case PreviewFailed = 'preview_failed';
    case CopyFailed = 'copy_failed';
    case RerunFailed = 'rerun_failed';
    case VerificationFailed = 'verification_failed';
    case Interrupted = 'interrupted';
    case AuthorizationFailed = 'authorization_failed';
    case TimeLimit = 'time_limit';
    case TransferLimit = 'transfer_limit';

    public function guidance(): string
    {
        return match ($this) {
            self::FolderMissing => 'A selected source folder was not visible over IMAP. Check the exact Google label name and whether it is available in IMAP.',
            self::LoginFailed => 'A mailbox login failed. Ask for fresh Google authorization and check the saved destination credentials.',
            self::PreviewFailed => 'The folder preview failed before copying. Check the mailbox and folder settings.',
            self::CopyFailed => 'The copy stopped before finishing. Some messages may already be on the destination.',
            self::RerunFailed => 'The copy ran, but the verification rerun could not finish.',
            self::VerificationFailed => 'The rerun did not verify matching folders with zero new copies.',
            self::Interrupted => 'The worker stopped without recording a completed result.',
            self::TransferLimit => 'The migration reached its configured transfer-size limit. Messages already copied remain on the destination. Ask the operator to review the limit, then reconnect and retry.',
            self::TimeLimit => 'The migration reached its configured runtime limit. Review the result before retrying the remaining work.',
            self::AuthorizationFailed => 'Google access could not be renewed. Ask the recipient to reconnect before reviewing and retrying the migration.',
        };
    }
}
