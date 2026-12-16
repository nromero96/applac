<?php

namespace Tests\Unit;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RateQuotationWebTest extends TestCase
{
    private $quotations;
    private $users;
    private $customer;
    private $cursors = [];

    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container();
        Facade::setFacadeApplication($container);
        $logger = Mockery::mock();
        $logger->shouldReceive('info');
        $container->instance('log', $logger);
        if (!class_exists('Storage', false)) {
            class_alias(Storage::class, 'Storage');
        }
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00'));
        $this->quotations = Mockery::mock('alias:App\\Models\\Quotation');
        $this->users = Mockery::mock('alias:App\\Models\\User');
        $guests = Mockery::mock('alias:App\\Models\\GuestUser');
        $settings = Mockery::mock('alias:App\\Models\\Setting');
        $settings->shouldReceive('where->first')->andReturn((object) ['value' => '[10,20,30]']);
        $this->customer = (object) [
            'email' => 'prospect@new-company.test',
            'business_role' => 'Manufacturer',
            'ea_shipments' => 'Between 11-50',
        ];
        $this->users->shouldReceive('find')->with(100)->andReturn($this->customer);
        $locationQuery = Mockery::mock();
        $locationQuery->shouldReceive('value')->with('location')->andReturn('231');
        $this->users->shouldReceive('where')->with('id', 100)->andReturn($locationQuery);
        $domainQuery = Mockery::mock();
        $domainQuery->shouldReceive('first')->andReturn(null);
        $this->users->shouldReceive('where')->with('email', 'like', '%@new-company.test')
            ->andReturn($domainQuery)->byDefault();
        $guests->shouldReceive('where->orderBy->offset->limit->first')->andReturn(null);

        Storage::swap(Mockery::mock());
        Storage::shouldReceive('exists')->andReturnUsing(function ($file) {
            return array_key_exists($file, $this->cursors);
        });
        Storage::shouldReceive('get')->andReturnUsing(function ($file) {
            return $this->cursors[$file] ?? 0;
        });
        Storage::shouldReceive('put')->andReturnUsing(function ($file, $value) {
            $this->cursors[$file] = $value;
            return true;
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    private function inquiry($id = 1, $value = 0)
    {
        $quotation = Mockery::mock();
        foreach ([
            'id' => $id,
            'customer_user_id' => 100,
            'guest_user_id' => null,
            'origin_country_id' => '231',
            'destination_country_id' => '7',
            'mode_of_transport' => 'FCL (Full Container Load)',
            'declared_value' => $value,
            'status' => 'Pending',
            'shipment_ready_date' => 'Ready to ship now',
            'assigned_user_id' => null,
        ] as $key => $val) {
            $quotation->$key = $val;
        }
        $quotation->shouldReceive('save')->andReturn(true);
        $this->quotations->shouldReceive('find')->with($id)->andReturn($quotation);
        return $quotation;
    }

    private function expectCounts(array $counts, $rating = 4, $inquiryId = 1)
    {
        // Compile the actual query; replace only database execution.
        $connection = Mockery::mock(new Connection(null))->makePartial();
        $connection->shouldReceive('select')->once()->andReturnUsing(function ($sql, $bindings) use ($counts, $rating, $inquiryId) {
            $this->assertStringNotContainsString('status', $sql);
            $this->assertStringContainsString('"rating" = ?', $sql);
            $this->assertStringContainsString('"created_at" between ? and ?', $sql);
            $this->assertStringContainsString('COUNT(*) as inquiry_count', $sql);
            $this->assertStringContainsString('group by "assigned_user_id"', $sql);
            $this->assertSame([10, 20, 30, $rating], array_slice($bindings, 0, 4));
            $this->assertSame('2026-12-02 12:00:00', (string) $bindings[4]);
            $this->assertSame('2026-12-16 12:00:00', (string) $bindings[5]);
            $this->assertSame($inquiryId, $bindings[6]);
            $rows = [];
            foreach ($counts as $id => $count) {
                $rows[] = (object) ['assigned_user_id' => $id, 'inquiry_count' => $count];
            }
            return $rows;
        });
        $this->quotations->shouldReceive('whereIn')->with('assigned_user_id', [10, 20, 30])->once()
            ->andReturn((new Builder($connection))->from('quotations')->whereIn('assigned_user_id', [10, 20, 30]));
    }

    /** @dataProvider highRatings */
    public function test_each_level_selects_its_least_loaded_user($value, $expectedRating)
    {
        $quotation = $this->inquiry(1, $value);
        $this->expectCounts([10 => 4, 20 => 1, 30 => 3], $expectedRating);

        $this->assertSame($expectedRating, rateQuotationWeb(1));
        $this->assertSame(20, $quotation->assigned_user_id);
        $this->assertSame(['current_index_rating_' . $expectedRating . '.txt' => 2], $this->cursors);
    }

    public function highRatings(): array
    {
        return [[0, 4], [24000, 4.5], [26000, 5]];
    }

    public function test_zero_counts_are_included_and_ties_skip_users_with_higher_counts()
    {
        $quotation = $this->inquiry();
        $this->expectCounts([20 => 3]);
        $this->cursors['current_index_rating_4.txt'] = 1;

        rateQuotationWeb(1);

        $this->assertSame(30, $quotation->assigned_user_id);
        $this->assertSame(0, $this->cursors['current_index_rating_4.txt']);
    }

    public function test_empty_history_starts_at_the_first_eligible_user()
    {
        $quotation = $this->inquiry();
        $this->expectCounts([]);

        rateQuotationWeb(1);

        $this->assertSame(10, $quotation->assigned_user_id);
    }

    public function test_counts_are_recalculated_for_each_assignment()
    {
        $first = $this->inquiry(1);
        $second = $this->inquiry(2);
        $this->expectCounts([10 => 1, 20 => 0, 30 => 1], 4, 1);
        // After the first assignment everyone has one inquiry. Resume after user 20.
        $this->expectCounts([10 => 1, 20 => 1, 30 => 1], 4, 2);

        rateQuotationWeb(1);
        rateQuotationWeb(2);

        $this->assertSame(20, $first->assigned_user_id);
        $this->assertSame(30, $second->assigned_user_id);
    }

    public function test_each_high_level_breaks_ties_with_its_own_cursor()
    {
        $this->cursors = [
            'current_index_rating_4.txt' => 1,
            'current_index_rating_4.5.txt' => 2,
            'current_index_rating_5.txt' => 0,
        ];
        $id = 1;
        foreach ($this->highRatings() as [$value, $rating]) {
            $quotation = $this->inquiry($id, $value);
            $this->expectCounts([10 => 2, 20 => 2, 30 => 2], $rating, $id);
            $expectedUser = [20, 30, 10][$id - 1];
            rateQuotationWeb($id);
            $this->assertSame($expectedUser, $quotation->assigned_user_id);
            $id++;
        }
        $this->assertSame([
            'current_index_rating_4.txt' => 2,
            'current_index_rating_4.5.txt' => 0,
            'current_index_rating_5.txt' => 1,
        ], $this->cursors);
    }

    public function test_medium_ratings_have_an_independent_round_robin()
    {
        $first = $this->inquiry(1);
        $second = $this->inquiry(2, 24000);
        $this->customer->ea_shipments = 'One-time shipment';
        $this->cursors['current_index.txt'] = 2;
        $this->cursors['current_index_rating_4.txt'] = 1;

        $this->assertSame(3, rateQuotationWeb(1));
        $this->assertSame(3.5, rateQuotationWeb(2));
        $this->assertSame(10, $first->assigned_user_id);
        $this->assertSame(20, $second->assigned_user_id);
        $this->assertSame(2, $this->cursors['current_index.txt']);
        $this->assertSame(1, $this->cursors['current_index_rating_4.txt']);
    }

    public function test_registered_domain_keeps_its_assigned_user()
    {
        $quotation = $this->inquiry();
        $domainQuery = Mockery::mock();
        $domainQuery->shouldReceive('first')->andReturn((object) ['id' => 200]);
        $this->users->shouldReceive('where')->with('email', 'like', '%@new-company.test')->andReturn($domainQuery);
        $this->quotations->shouldReceive('where->whereNotNull->orderBy->first')
            ->andReturn((object) ['assigned_user_id' => 30]);

        rateQuotationWeb(1);

        $this->assertSame(30, $quotation->assigned_user_id);
        $this->assertSame([], $this->cursors);
    }

    public function test_low_rating_corporate_email_is_not_declined()
    {
        $quotation = $this->inquiry();
        $this->customer->business_role = 'Individual / Private Person';
        $this->cursors['current_index.txt'] = 1;

        $this->assertSame(0, rateQuotationWeb(1));
        $this->assertSame(20, $quotation->assigned_user_id);
        $this->assertSame('Pending', $quotation->status);
        $this->assertSame(['current_index.txt' => 2], $this->cursors);
    }

    public function test_low_rating_personal_email_still_queues_the_decline()
    {
        $quotation = $this->inquiry();
        $this->customer->email = 'prospect@gmail.com';
        $this->customer->business_role = 'Individual / Private Person';
        $emailQuery = Mockery::mock();
        $emailQuery->shouldReceive('first')->andReturn(null);
        $this->users->shouldReceive('where')->with('email', 'prospect@gmail.com')->andReturn($emailQuery);
        $quotation->shouldReceive('update')->once()->with(Mockery::on(function ($values) {
            return $values['status'] === 'Unqualified' && $values['auto_unqualified'] === true;
        }));
        $notes = Mockery::mock('alias:App\\Models\\QuotationNote');
        $notes->shouldReceive('create')->once()->with(Mockery::on(function ($values) {
            return $values['reason'] === 'Low Rating Auto-Decline';
        }));
        $emails = Mockery::mock('alias:App\\Models\\QuotePendingEmail');
        $emails->shouldReceive('create')->once()->with(Mockery::on(function ($values) {
            return $values['quotation_id'] === 1
                && $values['email'] === 'prospect@gmail.com'
                && $values['type'] === 'Unqualified'
                && $values['status'] === 'pending';
        }));

        $this->assertSame(0, rateQuotationWeb(1));
        $this->assertSame(10, $quotation->assigned_user_id);
    }
}
