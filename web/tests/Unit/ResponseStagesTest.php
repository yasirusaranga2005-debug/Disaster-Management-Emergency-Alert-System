<?php

namespace Tests\Unit;

use App\Services\ResponseProgress as Stages;
use PHPUnit\Framework\TestCase;

class ResponseStagesTest extends TestCase
{
    public function test_team_steps_are_ordered_and_end_without_closing_the_incident(): void
    {
        $this->assertSame(['Acknowledged','En route','On scene','Work complete',null],
            array_map(fn ($n) => Stages::next($n),range(0,4)));
        $this->assertNull(Stages::next(-1));
    }

    public function test_dispatch_requires_an_active_assignment(): void
    {
        foreach (['Verified','Under Investigation'] as $state) {
            $this->assertContains(Stages::DISPATCHED,Stages::options($state,true));
            $this->assertNotContains(Stages::DISPATCHED,Stages::options($state,false));
        }
    }

    public function test_evacuation_is_optional(): void
    {
        $this->assertSame(['Area Evacuated','Situation Under Control'],Stages::options(Stages::DISPATCHED,true));
        $this->assertSame(['Situation Under Control'],Stages::options('Area Evacuated',false));
    }

    public function test_closure_needs_control_and_no_active_team(): void
    {
        foreach (Stages::ROUTABLE as $state) {
            $this->assertNotContains('Closed',Stages::options($state,false));
        }
        $this->assertSame([],Stages::options(Stages::CONTROLLED,true));
        $this->assertSame(['Closed'],Stages::options(Stages::CONTROLLED,false));
    }

    public function test_terminal_invalid_and_unverified_cases_have_no_actions(): void
    {
        foreach (['Reported','Rejected','Closed','Unknown'] as $state) {
            $this->assertSame([],Stages::options($state,true));
        }
    }
}