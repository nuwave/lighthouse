<?php declare(strict_types=1);

namespace Benchmarks;

use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\Attribute\Warmup;

#[Warmup(1)]
final class HugeResponseBench extends GraphQLBench
{
    private const SCHEMA = /** @lang GraphQL */ <<<'GRAPHQL'
    type Query {
      parent: Parent
        @field(resolver: "Benchmarks\\HugeResponseParent")
    }

    type Parent {
      name: String!
      children: [Child!]!
    }

    type Child {
      name: String!
      parent: Parent!
    }
    GRAPHQL;

    #[Before]
    public function boot(): void
    {
        $this->bootApplication(self::SCHEMA);
    }

    #[Expected(instructions: '3.841M', cycles: '5.918M', memory: '98.97KiB')]
    public function benchmark1(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
          parent {
            name
          }
        }
        GRAPHQL);
    }

    #[Expected(instructions: '8.363M', cycles: '12.29M', memory: '101.7KiB')]
    public function benchmark100(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
          parent {
            children {
              name
            }
          }
        }
        GRAPHQL);
    }

    #[Expected(instructions: '415.0M', cycles: '592.2M', memory: '4.129MiB')]
    public function benchmark10k(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
          parent {
            children {
              parent {
                children {
                  name
                }
              }
            }
          }
        }
        GRAPHQL);
    }
}
