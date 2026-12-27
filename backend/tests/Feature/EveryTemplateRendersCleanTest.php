<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Services\Whatsapp\TemplateRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * No message the product ships leaves a placeholder in front of a customer, whoever the customer is: a lead that
 * arrived as a bare phone number (no name, project, city, owner) and a fully described one, in two workspaces.
 */
class EveryTemplateRendersCleanTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string,string}> label and text of every shipped message, subject lines included */
    private function shipped(): array
    {
        $out = [];
        $take = function (string $where, array $row) use (&$out) {
            foreach (['subject', 'body'] as $field) {
                if (! empty($row[$field])) {
                    $out[] = ["{$where}:{$field}", $row[$field]];
                }
            }
        };

        foreach (MessageTemplate::DEFAULTS as $i => $row) {
            $take("defaults.{$i}", $row);
        }
        foreach (MessageTemplate::EMAIL_DEFAULTS as $i => $row) {
            $take("email.{$i}", $row);
        }
        foreach (MessageTemplate::INTERESTED_DEFAULTS as $channel => $rows) {
            foreach ($rows as $i => $row) {
                $take("interested.{$channel}.{$i}", $row);
            }
        }
        foreach (['QUALIFICATION_DEFAULT', 'NURTURE_DEFAULT', 'BROCHURE_DEFAULT'] as $const) {
            if (defined(MessageTemplate::class.'::'.$const)) {
                $take($const, constant(MessageTemplate::class.'::'.$const));
            }
        }

        return $out;
    }

    public function test_no_shipped_message_reaches_a_customer_with_a_placeholder_or_an_empty_shell_in_two_workspaces(): void
    {
        $this->assertGreaterThan(10, count($this->shipped()), 'the sweep must see every shipped message');

        foreach (['Sweep A', 'Sweep B'] as $name) {
            $t = $this->provisionTenant($name);
            [$bare, $full] = $this->asTenant($t['tenant'], fn () => [
                Lead::create(['full_name' => '', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new']),
                Lead::create(['full_name' => 'سلمان العتيبي', 'city' => 'الرياض', 'phone_normalized' => '+9665512'.self::uniqueDigits(5), 'status' => 'new', 'assigned_to' => $t['admin']->id]),
            ]);

            $renderer = app(TemplateRenderer::class);

            foreach ([$bare, $full] as $lead) {
                foreach ($this->shipped() as [$label, $text]) {
                    $rendered = $this->asTenant($t['tenant'], fn () => $renderer->render($text, $lead->fresh()));

                    $this->assertStringNotContainsString('{{', $rendered, "{$label} leaves a placeholder open");
                    $this->assertStringNotContainsString('}}', $rendered, "{$label} leaves a placeholder open");
                    $this->assertDoesNotMatchRegularExpression('/\(\s*\)|\[\s*\]|«\s*»|"\s*"/u', $rendered, "{$label} leaves an empty shell");
                    // A subject that closes up to nothing falls back to the template's name (EmailSender); a body never may.
                    str_ends_with($label, ':subject') || $this->assertNotSame('', trim($rendered), "{$label} renders to nothing");
                    $this->assertStringNotContainsString('+966', $rendered, "{$label} must not print the phone number");
                }
            }
        }
    }
}
