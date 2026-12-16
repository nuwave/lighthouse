<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Illuminate\Support\Facades\Event;
use Tests\DBTestCase;
use Tests\Integration\Schema\Directives\Fixtures\CompanyWasCreatedEvent;
use Tests\Utils\Models\Company;

final class EventDirectiveTest extends DBTestCase
{
    public function testDispatchesAnEvent(): void
    {
        Event::fake([
            CompanyWasCreatedEvent::class,
        ]);

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Company {
            id: ID!
            name: String!
        }

        type Mutation {
            createCompany(name: String): Company @create
                @event(dispatch: "Tests\\Integration\\Schema\\Directives\\Fixtures\\CompanyWasCreatedEvent")
        }
        GRAPHQL;

        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createCompany(name: "foo") {
                id
                name
            }
        }
        GRAPHQL);

        $company = Company::query()->sole();

        $response->assertJson([
            'data' => [
                'createCompany' => [
                    'id' => (string) $company->id,
                    'name' => 'foo',
                ],
            ],
        ]);

        Event::assertDispatched(CompanyWasCreatedEvent::class, static fn ($event): bool => $event->company->id === $company->id
            && $event->company->name === 'foo');
    }
}
