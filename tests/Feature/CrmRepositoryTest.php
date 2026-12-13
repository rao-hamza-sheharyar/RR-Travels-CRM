<?php

namespace Tests\Feature;

use App\Repositories\CrmRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrmRepositoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_repository_handles_core_record_lifecycle(): void
    {
        $repository = app(CrmRepository::class);

        $created = $repository->create('crm_leads', [
            'name' => 'QA Test Lead',
            'destination' => 'Jeddah',
            'stage' => 'New Lead',
            'value' => 1500,
        ]);

        $this->assertSame('QA Test Lead', $created['name']);

        $updated = $repository->update('crm_leads', (int) $created['id'], [
            'stage' => 'Quoted',
        ]);

        $this->assertSame('Quoted', $updated['stage']);
        $this->assertNotEmpty($repository->list('crm_leads'));

        $repository->delete('crm_leads', (int) $created['id']);

        $this->assertNull($repository->find('crm_leads', (int) $created['id']));
    }
}
