<?php

namespace Tests\Unit\Catalog;

use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\PageStatus;
use PHPUnit\Framework\TestCase;

class EnumsTest extends TestCase
{
    public function test_listing_status_uses_the_plain_words(): void
    {
        $this->assertSame('Draft', ListingStatus::Draft->label());
        $this->assertSame('On the site', ListingStatus::Published->label());
        $this->assertSame('Hidden', ListingStatus::Archived->label());
        $this->assertSame(['draft', 'published', 'archived'], array_column(ListingStatus::cases(), 'value'));
    }

    public function test_page_status_uses_the_plain_words(): void
    {
        $this->assertSame('Draft', PageStatus::Draft->label());
        $this->assertSame('On the site', PageStatus::Published->label());
    }

    public function test_availability_has_four_states_and_the_studio_offers_three(): void
    {
        $this->assertSame(['not_for_sale', 'available', 'on_hold', 'sold'], array_column(Availability::cases(), 'value'));
        $this->assertSame(['Not for sale', 'Available', 'On hold', 'Sold'], array_map(fn (Availability $a) => $a->label(), Availability::cases()));
        $this->assertNotContains(Availability::OnHold, Availability::studioChoices());
        $this->assertCount(3, Availability::studioChoices());
    }
}
