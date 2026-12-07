<?php

namespace Tests\Unit;

use App\Exceptions\MessagingException;
use App\Services\BroadcastService;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class BroadcastAudienceCsvTest extends TestCase
{
    public function test_phone_number_column_is_required_and_extra_columns_are_optional(): void
    {
        $file = UploadedFile::fake()->createWithContent(
            'recipients.csv',
            "phone_number,name,email\n+1 (555) 123-4567,Ada,ada@example.com\n+44 20 7183 8750,,\n+1 (555) 123-4567,Duplicate,\n",
        );

        $this->assertSame(
            ['15551234567', '442071838750'],
            $this->parsePhones($file),
        );
    }

    public function test_csv_without_phone_column_returns_a_clear_validation_error(): void
    {
        $file = UploadedFile::fake()->createWithContent(
            'recipients.csv',
            "name,email\nAda,ada@example.com\n",
        );

        try {
            $this->parsePhones($file);
        } catch (MessagingException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertStringContainsString('phone_number column', $exception->getMessage());

            return;
        }

        $this->fail('A CSV without a phone number column should be rejected.');
    }

    public function test_import_summary_counts_valid_invalid_duplicate_and_empty_rows(): void
    {
        $file = UploadedFile::fake()->createWithContent(
            'recipients.csv',
            "phone_number,name\n+1 (555) 123-4567,Ada\n+1 555 123 4567,Duplicate\n12345,Bad\n,Missing phone\n,\n",
        );

        $result = $this->parsePhoneImport($file);

        $this->assertSame(['15551234567'], $result['phones']);
        $this->assertSame([
            'total_rows' => 5,
            'valid' => 1,
            'invalid' => 2,
            'duplicates' => 1,
            'empty' => 1,
        ], array_intersect_key($result['summary'], array_flip([
            'total_rows', 'valid', 'invalid', 'duplicates', 'empty',
        ])));
        $this->assertCount(2, $result['summary']['invalid_examples']);
        $this->assertSame(4, $result['summary']['rejected_count']);
    }

    public function test_streamed_csv_import_handles_more_than_ten_thousand_rows(): void
    {
        $rows = ['phone_number'];
        for ($index = 0; $index < 10005; $index++) {
            $rows[] = '+1'.(string) (5000000000 + $index);
        }
        $rows[] = '+1'.(string) 5000000000;
        $rows[] = '';
        $rows[] = '12345';

        $file = UploadedFile::fake()->createWithContent('large.csv', implode("\n", $rows));
        $result = $this->parsePhoneImport($file);

        $this->assertCount(10005, $result['phones']);
        $this->assertSame(10008, $result['summary']['total_rows']);
        $this->assertSame(10005, $result['summary']['valid']);
        $this->assertSame(1, $result['summary']['duplicates']);
        $this->assertSame(1, $result['summary']['empty']);
        $this->assertSame(1, $result['summary']['invalid']);
        $this->assertSame(3, $result['summary']['rejected_count']);
    }

    #[DataProvider('bulkImportRowCounts')]
    public function test_import_parser_handles_bulk_recipient_sizes(int $count): void
    {
        $rows = ['phone_number'];
        for ($index = 0; $index < $count; $index++) {
            $rows[] = '1'.str_pad((string) $index, 10, '0', STR_PAD_LEFT);
        }

        $file = UploadedFile::fake()->createWithContent('bulk.csv', implode("\n", $rows));
        $result = $this->parsePhoneImport($file);

        $this->assertCount($count, $result['phones']);
        $this->assertSame($count, $result['summary']['valid']);
        $this->assertSame($count, $result['summary']['total_rows']);
    }

    public static function bulkImportRowCounts(): array
    {
        return [
            'one thousand' => [1000],
            'ten thousand' => [10000],
            'fifty thousand' => [50000],
            'one hundred thousand' => [100000],
        ];
    }

    private function parsePhones(UploadedFile $file): array
    {
        $service = (new ReflectionClass(BroadcastService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(BroadcastService::class, 'parsePhones');

        return $method->invoke($service, ['phones' => '', 'csv_file' => $file]);
    }

    private function parsePhoneImport(UploadedFile $file): array
    {
        $service = (new ReflectionClass(BroadcastService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(BroadcastService::class, 'parsePhoneImport');

        return $method->invoke($service, ['phones' => '', 'csv_file' => $file]);
    }
}
