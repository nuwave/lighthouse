<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Tests\DBTestCase;
use Tests\Utils\Models\Company;

final class CreateManyDirectiveTest extends DBTestCase
{
    public function testCreateFromFieldArguments(): void
    {
        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Company {
            id: ID!
            name: String!
        }

        input CreateCompanyInput {
            name: String!
        }

        type Mutation {
            createCompanies(inputs: [CreateCompanyInput!]!): [Company!]! @createMany
        }
        GRAPHQL;

        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createCompanies(inputs: [
                {
                    name: "foo"
                }
                {
                    name: "bar"
                }
            ]) {
                id
                name
            }
        }
        GRAPHQL);

        $foo = Company::query()->where('name', 'foo')->sole();
        $bar = Company::query()->where('name', 'bar')->sole();

        $response->assertJson([
            'data' => [
                'createCompanies' => [
                    [
                        'id' => (string) $foo->id,
                        'name' => 'foo',
                    ],
                    [
                        'id' => (string) $bar->id,
                        'name' => 'bar',
                    ],
                ],
            ],
        ]);
    }
}
