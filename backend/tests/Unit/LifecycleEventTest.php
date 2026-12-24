<?php

namespace Tests\Unit;

use App\Domain\Lifecycle\LifecycleEvent;
use PHPUnit\Framework\TestCase;

class LifecycleEventTest extends TestCase
{
    public function test_the_vocabulary_has_the_fourteen_events_the_program_agreed_on(): void
    {
        $this->assertCount(14, LifecycleEvent::cases());
        $this->assertSame(array_unique(LifecycleEvent::wireNames()), LifecycleEvent::wireNames());
    }

    public function test_an_older_name_reads_as_the_same_event(): void
    {
        $this->assertSame(LifecycleEvent::LeadAccepted, LifecycleEvent::fromWire('lead.created'));
        $this->assertSame(LifecycleEvent::DealWon, LifecycleEvent::fromWire('lead.sale_completed'));
        $this->assertSame(LifecycleEvent::DealLost, LifecycleEvent::fromWire('lead.lost'));
        $this->assertSame(LifecycleEvent::FollowupDue, LifecycleEvent::fromWire('lead.task_overdue'));
        $this->assertSame(LifecycleEvent::SlaBreached, LifecycleEvent::fromWire('lead.sla_breached'));
    }

    public function test_an_unknown_name_is_not_guessed(): void
    {
        $this->assertNull(LifecycleEvent::fromWire('lead.invented'));
        $this->assertNull(LifecycleEvent::fromWire(''));
        $this->assertNull(LifecycleEvent::fromWire(null));
    }

    public function test_every_spelling_round_trips_to_its_case(): void
    {
        foreach (LifecycleEvent::cases() as $event) {
            foreach ($event->spellings() as $name) {
                $this->assertSame($event, LifecycleEvent::fromWire($name), $name);
            }
            $this->assertSame($event, LifecycleEvent::fromWire($event->legacy()));
        }
    }

    public function test_only_a_deal_outcome_is_terminal_and_only_a_person_makes_a_human_action(): void
    {
        $terminal = array_filter(LifecycleEvent::cases(), fn ($e) => $e->isTerminal());
        $this->assertEqualsCanonicalizing([LifecycleEvent::DealWon, LifecycleEvent::DealLost], array_values($terminal));
        $this->assertFalse(LifecycleEvent::ReplyReceived->isHumanAction());
        $this->assertTrue(LifecycleEvent::ContactAttempted->isHumanAction());
    }
}
