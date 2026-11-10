<?php

namespace App\Support;

enum TestFailure: string
{
    case FolderMissing = 'folder_missing';
    case FolderPlanInvalid = 'folder_plan_invalid';
    case FolderMappingConflict = 'folder_mapping_conflict';
    case LoginFailed = 'login_failed';
    case PreviewFailed = 'preview_failed';
    case CopyFailed = 'copy_failed';
    case RerunFailed = 'rerun_failed';
    case VerificationFailed = 'verification_failed';
    case VerificationCheckFailed = 'verification_check_failed';
    case MessagesMissing = 'messages_missing';
    case Interrupted = 'interrupted';
    case Cancelled = 'cancelled';
    case AuthorizationFailed = 'authorization_failed';
    case TimeLimit = 'time_limit';
    case TransferLimit = 'transfer_limit';

    public function guidance(): string
    {
        return match ($this) {
            self::FolderMissing => 'A selected source folder was not visible over IMAP. Check the exact folder name and whether it is available in IMAP.',
            self::FolderPlanInvalid => 'The destination folder paths could not be used. Check for duplicate paths, unsupported folder names, or a change in the destination folder layout.',
            self::FolderMappingConflict => 'Two or more selected folders resolve to the same destination. Deselect a conflicting folder or give it a different destination, then run preflight again.',
            self::LoginFailed => 'A mailbox connection failed. Check the source and destination logins before trying again.',
            self::PreviewFailed => 'The folder preview failed before copying. Check the mailbox and folder settings.',
            self::CopyFailed => 'The copy stopped before finishing. Some messages may already be on the destination.',
            self::RerunFailed => 'The copy ran, but the verification rerun could not finish.',
            self::VerificationFailed => 'The rerun did not verify matching folders with zero new copies.',
            self::Cancelled => 'The operator cancelled this migration. Messages already copied remain on the destination. Reconnect, run preflight and approve again to resume the original scope.',
            self::VerificationCheckFailed => 'The read-only verification could not finish. Check the mailbox connections and try Verify only again.',
            self::MessagesMissing => 'Verification found messages still missing from the destination.',
            self::Interrupted => 'The worker stopped without recording a completed result.',
            self::TransferLimit => 'The migration reached its configured transfer-size limit. Messages already copied remain on the destination. Ask the operator to review the limit, then retry the original scope.',
            self::TimeLimit => 'The migration reached its configured runtime limit. Review the result before retrying the remaining work.',
            self::AuthorizationFailed => 'Source access could not be renewed. Retry the saved connection if available; ask the recipient to reconnect only if access is no longer valid.',
        };
    }
}
