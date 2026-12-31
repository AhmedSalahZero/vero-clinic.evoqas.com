<?php

namespace Tests\Unit;

use App\Support\SharedList;
use PHPUnit\Framework\TestCase;

/** Two people keep one list (services, tests, medicines): each one's save writes only what that person changed. No database. */
class SharedListTest extends TestCase
{
    public function test_a_row_somebody_else_added_stays(): void
    {
        // the doctor's screen has the consultation (1) and adds an ECG (3), the nurse added a dressing (2) meanwhile
        $this->assertSame([1 => 1, 3 => 1, 2 => 1], SharedList::merge([1 => 1, 3 => 1], [3], [1 => 1, 2 => 1]));
    }

    public function test_a_row_somebody_else_removed_does_not_come_back(): void
    {
        $this->assertSame([1 => 1, 3 => 1], SharedList::merge([1 => 1, 2 => 1, 3 => 1], [3], [1 => 1]));
    }

    public function test_a_row_that_was_not_changed_here_keeps_what_somebody_else_wrote(): void
    {
        $this->assertSame([1 => 5, 3 => 1], SharedList::merge([1 => 1, 3 => 1], [3], [1 => 5]));
        $this->assertSame([1 => 5], SharedList::merge([1 => 1], [], [1 => 5]));
    }

    public function test_a_row_removed_here_is_removed(): void
    {
        $this->assertSame([1 => 1], SharedList::merge([1 => 1], [2], [1 => 1, 2 => 1]));
        $this->assertSame([], SharedList::merge([], [1], [1 => 1]));
    }

    public function test_the_same_row_changed_by_both_follows_this_screen(): void
    {
        $this->assertSame([1 => 2], SharedList::merge([1 => 2], [1], [1 => 9]));
        $this->assertSame([1 => 2], SharedList::merge([1 => 2], [1], []));
    }

    public function test_a_screen_that_does_not_say_what_it_changed_replaces_the_list(): void
    {
        $this->assertSame([1 => 1], SharedList::merge([1 => 1], null, [1 => 5, 2 => 1]));
    }

    public function test_the_same_medicine_twice_is_two_rows(): void
    {
        $now = ['Prednisolone#1' => '40 mg', 'Prednisolone#2' => '20 mg', 'Omeprazole#1' => '20 mg'];
        $mine = ['Prednisolone#1' => '40 mg', 'Prednisolone#2' => '10 mg'];

        $this->assertSame($mine + ['Omeprazole#1' => '20 mg'], SharedList::merge($mine, ['Prednisolone#2'], $now));
    }

    public function test_a_name_is_matched_exactly_and_a_number_as_text_is_the_same_number(): void
    {
        $this->assertSame(['0#1' => 'a'], SharedList::merge([], ['abc#1'], ['0#1' => 'a']));
        $this->assertSame([], SharedList::merge([], ['7'], [7 => 1]));
    }
}
