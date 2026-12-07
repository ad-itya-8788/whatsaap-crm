<?php

namespace Tests\Unit;

use App\Exceptions\MessagingException;
use App\Services\BroadcastService;
use Illuminate\Http\UploadedFile;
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

    private function parsePhones(UploadedFile $file): array
    {
        $service = (new ReflectionClass(BroadcastService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(BroadcastService::class, 'parsePhones');

        return $method->invoke($service, ['phones' => '', 'csv_file' => $file]);
    }
}
