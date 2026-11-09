<?php

namespace Tests;

use App\Support\CopyControls;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

final class CopyControlsTest extends TestCase
{
    public function test_controls_are_saved_and_approved_as_one_scope(): void
    {
        $controls = CopyControls::fromInput([
            'date_from' => '2024-01-01', 'date_through' => '2024-01-31',
            'folder_mapping' => 'INBOX=Imported Inbox',
            'gmail_labels' => 'skip_duplicates',
        ], ['INBOX'], true);
        $this->assertSame(['INBOX' => 'Imported Inbox'], $controls['folder_mapping']);
        $this->assertTrue(CopyControls::valid(['folders' => ['INBOX'], 'source_provider' => 'google'] + $controls));
        $this->assertFalse(CopyControls::valid(['folders' => ['INBOX'], 'exclude_folders' => ['INBOX']] + $controls));
    }

    #[DataProvider('invalidControls')]
    public function test_invalid_controls_are_rejected(array $input): void
    {
        $this->expectException(ValidationException::class);
        CopyControls::fromInput($input, ['INBOX', 'Trash'], true);
    }

    public static function invalidControls(): array
    {
        return [
            'reversed dates' => [['date_from' => '2024-02-01', 'date_through' => '2024-01-01']],
            'invalid date' => [['date_from' => '2024-02-30']],
            'unknown mapping' => [['folder_mapping' => 'Other=Destination']],
            'colliding mapping' => [['folder_mapping' => 'INBOX=Trash']],
            'unsupported Gmail mode' => [['gmail_labels' => 'delete']],
        ];
    }
}
