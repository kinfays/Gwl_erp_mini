<?php

namespace Tests\Feature\Commercial;

use App\Services\Commercial\CommercialScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CommercialScopeTest extends CommercialTestCase
{
    public function test_regional_office_staff_reach_every_commercial_district_of_their_region_and_nothing_else(): void
    {
        $expected = $this->ids([$this->sowutuom, $this->odorkor, $this->amasaman, $this->darkuman]);

        foreach ([$this->rcom(), $this->officer()] as $user) {
            $this->assertSame(CommercialScope::REGION, $this->scope()->level($user));
            $this->assertSame($expected, $this->ids($this->scope()->districts($user)->get()), 'never Head Office, never the regional office, never Ashanti');
            $this->assertTrue($this->scope()->mayUpload($user));
        }

        $this->assertTrue($this->scope()->mayManageTargets($this->rcom()));
        $this->assertFalse($this->scope()->mayManageTargets($this->officer()), 'a Commercial Officer does not set targets');

        $this->expectException(ModelNotFoundException::class);
        $this->scope()->findDistrict($this->rcom(), $this->kumasi->id);
    }

    public function test_a_district_based_officer_reads_only_their_district_and_cannot_upload(): void
    {
        $officer = $this->officer('CO002', $this->sowutuom);

        $this->assertSame(CommercialScope::DISTRICT, $this->scope()->level($officer));
        $this->assertSame([$this->sowutuom->id], $this->ids($this->scope()->districts($officer)->get()));
        $this->assertFalse($this->scope()->mayUpload($officer), 'the permission alone is not enough: upload is for the regional office');

        $this->expectException(ModelNotFoundException::class);
        $this->scope()->findDistrict($officer, $this->odorkor->id);
    }

    public function test_a_district_manager_is_read_only_on_their_own_district_403_and_404_on_a_sibling(): void
    {
        $manager = $this->districtManager('DM001', $this->odorkor);

        $this->assertSame([$this->odorkor->id], $this->ids($this->scope()->districts($manager)->get()));
        $this->assertFalse($this->scope()->mayUpload($manager));
        $this->assertTrue($this->scope()->seesCustomers($manager));

        try {
            $this->scope()->authorizeRegionWrite($manager, $this->accraWest->id);
            $this->fail('read-only');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        try {
            $this->scope()->authorizeRegionWrite($manager, $this->ashanti->id);
            $this->fail('another region');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->expectException(ModelNotFoundException::class);
        $this->scope()->findDistrict($manager, $this->sowutuom->id);
    }

    public function test_head_office_reaches_nothing_by_default_and_every_region_read_only_with_the_switch(): void
    {
        $viewer = $this->holder('HO001', $this->headOffice, ['commercial.view', 'commercial.upload']);

        $this->assertSame(CommercialScope::HEAD_OFFICE, $this->scope()->level($viewer));
        $this->assertSame([], $this->ids($this->scope()->districts($viewer)->get()), 'Head Office shares Accra West\'s region id and still sees nothing');
        $this->assertFalse($this->scope()->mayUpload($viewer));

        config(['gwl.commercial_head_office_reads_regions' => true]);

        $this->assertSame(
            $this->ids([$this->sowutuom, $this->odorkor, $this->amasaman, $this->darkuman, $this->kumasi]),
            $this->ids($this->scope()->districts($viewer)->get())
        );
        $this->assertFalse($this->scope()->mayUpload($viewer), 'Head Office never uploads');
    }

    public function test_super_admin_reads_all_and_no_region_means_nothing(): void
    {
        $this->assertSame(5, $this->scope()->districts($this->superAdmin())->count());
        $this->assertTrue($this->scope()->mayUpload($this->superAdmin()));

        $homeless = $this->homeless('NO001', ['regional_commercial_manager']);
        $this->assertSame(CommercialScope::NONE, $this->scope()->level($homeless));
        $this->assertSame(0, $this->scope()->districts($homeless)->count());
    }

    public function test_the_ranking_peers_are_the_region_of_the_viewer_even_for_a_district_user(): void
    {
        $manager = $this->districtManager('DM002', $this->sowutuom);

        $this->assertSame(
            $this->ids([$this->sowutuom, $this->odorkor, $this->amasaman, $this->darkuman]),
            $this->ids($this->scope()->peerDistricts($manager)->get())
        );
        $this->assertSame([$this->kumasi->id], $this->ids($this->scope()->peerDistricts($this->districtManager('DM003', $this->kumasi))->get()));
    }
}
