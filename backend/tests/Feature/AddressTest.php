<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_addresses_are_private_and_default_is_scoped_to_the_owner(): void
    {
        $owner = User::factory()->create()->refresh();
        $other = User::factory()->create()->refresh();
        $address = ['full_name' => 'Client Test', 'phone' => '0600000000', 'address_line' => '1 Rue Test', 'city' => 'Rabat'];
        $id = $this->actingAs($owner)->postJson('/api/v1/addresses', $address)->assertCreated()->json('id');
        $this->actingAs($other)->getJson('/api/v1/addresses')->assertOk()->assertJsonCount(0);
        $this->actingAs($other)->deleteJson('/api/v1/addresses/'.$id)->assertNotFound();
        $this->actingAs($other)->patchJson('/api/v1/addresses/'.$id, $address)->assertNotFound();
        $this->actingAs($owner)->patchJson('/api/v1/addresses/'.$id, array_merge($address, ['city' => 'Salé']))->assertOk();
        $this->assertDatabaseHas('addresses', ['id' => $id, 'city' => 'Salé']);
        $this->actingAs($owner)->getJson('/api/v1/addresses')->assertOk()->assertJsonPath('0.full_name', 'Client Test')->assertJsonPath('0.is_default', 1);
        $this->actingAs($owner)->postJson('/api/v1/addresses', $address + ['is_default' => true])->assertCreated();
        $this->assertDatabaseHas('addresses', ['id' => $id, 'is_default' => false]);
        $this->actingAs($owner)->deleteJson('/api/v1/addresses/'.$id)->assertOk();
    }
}
