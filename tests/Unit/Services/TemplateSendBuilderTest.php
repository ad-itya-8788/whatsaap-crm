<?php

namespace Tests\Unit\Services;

use App\Models\MessageTemplate;
use App\Services\TemplateSendBuilder;
use PHPUnit\Framework\TestCase;

class TemplateSendBuilderTest extends TestCase
{
    public function test_header_text_populates_a_positional_header_variable(): void
    {
        $template = new MessageTemplate([
            'header_type' => 'TEXT',
            'header_content' => 'Hello {{1}}',
        ]);

        $components = (new TemplateSendBuilder())->components($template, ['header_text' => 'Avery']);

        $this->assertSame([
            'type' => 'header',
            'parameters' => [['type' => 'text', 'text' => 'Avery']],
        ], $components[0]);
    }

    public function test_header_params_support_multiple_positional_and_named_variables(): void
    {
        $builder = new TemplateSendBuilder();
        $positional = new MessageTemplate([
            'header_type' => 'TEXT',
            'header_content' => '{{1}} {{2}}',
        ]);
        $named = new MessageTemplate([
            'header_type' => 'TEXT',
            'header_content' => 'Hello {{first_name}}',
        ]);

        $positionalComponents = $builder->components($positional, [
            'header_params' => ['Avery', 'Sharma'],
        ]);
        $namedComponents = $builder->components($named, [
            'header_params' => ['first_name' => 'Avery'],
        ]);

        $this->assertSame(
            [['type' => 'text', 'text' => 'Avery'], ['type' => 'text', 'text' => 'Sharma']],
            $positionalComponents[0]['parameters'],
        );
        $this->assertSame([
            'type' => 'text',
            'text' => 'Avery',
            'parameter_name' => 'first_name',
        ], $namedComponents[0]['parameters'][0]);
    }
}
