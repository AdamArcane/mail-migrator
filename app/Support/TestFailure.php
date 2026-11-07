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
        };
    }
}
