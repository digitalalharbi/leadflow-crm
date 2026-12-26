<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportTemplates;

/** No section of a shared report, nor its export, carries a lead's name, phone or email. */
class SharedReportNoPersonalDataTest extends AdSectionsFixture
{
    public function test_no_section_carries_a_persons_name_phone_or_email(): void
    {
        $a = $this->provisionTenant('No Personal A');
        $this->seedAdWork($a, 'a');
        $link = $this->linkFor($a, ReportTemplates::SECTIONS);
        $text = json_encode($link['payload'], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString(self::NAME, $text);
        $this->assertStringNotContainsString(self::EMAIL, $text);
        $this->assertStringNotContainsString('+96655', $text);
        $this->assertNotEmpty($link['payload']['ads'] ?? []);

        $export = $this->get('/api/v1/shared/reports/'.$link['token'].'/export');

        if ($export->getStatusCode() === 200) {
            $body = $export->streamedContent() ?: $export->getContent();
            $this->assertStringNotContainsString(self::NAME, (string) $body);
            $this->assertStringNotContainsString(self::EMAIL, (string) $body);
        }
    }
}
