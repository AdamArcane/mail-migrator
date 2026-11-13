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
    case WorkerDatabaseBusy = 'worker_database_busy';
    case Cancelled = 'cancelled';
    case AuthorizationFailed = 'authorization_failed';
    case TimeLimit = 'time_limit';
    case TransferLimit = 'transfer_limit';
    case ImapConnectionFailed = 'imap_connection_failed';
    case ImapTlsFailed = 'imap_tls_failed';
    case ImapAuthenticationFailed = 'imap_authentication_failed';
    case SourceImapAuthenticationFailed = 'source_imap_auth_failed';
    case DestinationImapAuthenticationFailed = 'destination_imap_auth_failed';
    case DestinationQuota = 'destination_quota';
    case DestinationStoreFailed = 'destination_store_failed';
    case SourceReadFailed = 'source_read_failed';
    case ImapFolderFailed = 'imap_folder_failed';
    case IncompleteFolderSync = 'incomplete_folder_sync';

    public static function fromTransferExit(int $exit): ?self
    {
        // Exit codes from the bundled imapsync executable.
        return match ($exit) {
            6, 129, 130, 137, 143, 152 => self::Interrupted,
            10, 101, 102 => self::ImapConnectionFailed,
            12 => self::ImapTlsFailed,
            16 => self::ImapAuthenticationFailed,
            161 => self::SourceImapAuthenticationFailed,
            162 => self::DestinationImapAuthenticationFailed,
            21 => self::FolderMissing,
            113 => self::DestinationQuota,
            114, 119 => self::DestinationStoreFailed,
            115 => self::SourceReadFailed,
            116, 117 => self::ImapFolderFailed,
            118 => self::TransferLimit,
            default => null,
        };
    }

    public function authenticationSide(): ?string
    {
        return match ($this) {
            self::SourceImapAuthenticationFailed => 'source',
            self::DestinationImapAuthenticationFailed => 'destination',
            default => null,
        };
    }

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
            self::WorkerDatabaseBusy => 'The worker could not confirm the migration was still active because the app database stayed busy.',
            self::TransferLimit => 'The migration reached its configured transfer-size limit. Messages already copied remain on the destination. Ask the operator to review the limit, then retry the original scope.',
            self::TimeLimit => 'The migration reached its configured runtime limit. Review the result before retrying the remaining work.',
            self::AuthorizationFailed => 'Source access could not be renewed. Retry the saved connection if available; ask the recipient to reconnect only if access is no longer valid.',
            self::ImapConnectionFailed => 'The worker could not open or keep an IMAP connection to a mailbox.',
            self::ImapTlsFailed => 'The worker could not establish a secure IMAP connection to a mailbox.',
            self::ImapAuthenticationFailed => 'An IMAP server refused the mailbox login. The worker did not identify which server.',
            self::SourceImapAuthenticationFailed => 'The source IMAP server refused the mailbox login.',
            self::DestinationImapAuthenticationFailed => 'The destination IMAP server refused the mailbox login.',
            self::DestinationQuota => 'The destination mailbox reported that its storage quota was exceeded.',
            self::DestinationStoreFailed => 'The destination IMAP server could not store a message.',
            self::SourceReadFailed => 'The worker could not fetch a message from the source IMAP server.',
            self::ImapFolderFailed => 'An IMAP server could not open or create a selected folder.',
            self::IncompleteFolderSync => 'The transfer summary did not confirm that every selected folder finished.',
        };
    }
}
