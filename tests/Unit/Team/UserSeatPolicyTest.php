<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class UserSeatPolicyTest extends TestCase
{
    public function testANewBusinessGetsThreeSeatsAndTheDefaultBusinessIsUnlimited(): void
    {
        $this->assertSame(3, UserSeatPolicy::max(false));
        $this->assertNull(UserSeatPolicy::max(true));
    }
    public function testCanAddUntilFull(): void
    {
        $this->assertTrue(UserSeatPolicy::canAdd(1, 3));
        $this->assertTrue(UserSeatPolicy::canAdd(2, 3));
        $this->assertFalse(UserSeatPolicy::canAdd(3, 3));
        $this->assertTrue(UserSeatPolicy::canAdd(40, null));
    }
    public function testTheFullMessageSaysWhatToDo(): void
    {
        $this->assertSame('All 3 places are in use. Remove someone to add another.', UserSeatPolicy::fullMessage(3));
    }
}
