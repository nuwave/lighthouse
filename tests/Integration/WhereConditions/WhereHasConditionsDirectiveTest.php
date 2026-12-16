<?php declare(strict_types=1);

namespace Tests\Integration\WhereConditions;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Nuwave\Lighthouse\WhereConditions\WhereConditionsServiceProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Category;
use Tests\Utils\Models\Location;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\User;

final class WhereHasConditionsDirectiveTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type User {
        id: ID!
        name: String
        email: String
        roles: [Role!]! @belongsToMany
    }

    type Post {
        id: ID!
        title: String
        body: String
        categories: [Category!] @belongsToMany
    }

    type Category {
        category_id: ID!
        name: String
        parent: Category @belongsTo
    }

    type Company {
        id: ID!
        name: String
    }

    type Role {
        id: Int!
        name: String!
    }

    type Location {
        id: ID!
        parent: Location @belongsTo
        children: [Location!] @hasMany
    }

    type Query {
        posts(
            hasUser: _ @whereHasConditions(relation: "user")
            hasCategories: _ @whereHasConditions(relation: "categories")
        ): [Post!]! @all

        users(
            hasCompany: _ @whereHasConditions(relation: "company")
            hasPost: _ @whereHasConditions(relation: "posts")
            hasRoles: _ @whereHasConditions(relation: "roles")
        ): [User!]! @all

        companies(
            hasUser: _ @whereHasConditions(relation: "users")
        ): [Company!]! @all

        whitelistedColumns(
            hasCompany: _ @whereHasConditions(relation: "company", columns: ["id", "camelCase"])
        ): [User!]! @all

        withoutRelation(
            hasCompany: _ @whereHasConditions
        ): [User!]! @all

        locations(
            hasParent: _ @whereHasConditions(columns: ["id"]),
            hasChildren: _ @whereHasConditions(columns: ["id"])
        ): [Location!]! @all
    }
    GRAPHQL;

    protected function getPackageProviders($app): array
    {
        return array_merge(
            parent::getPackageProviders($app),
            [WhereConditionsServiceProvider::class],
        );
    }

    public function testExistenceWithEmptyCondition(): void
    {
        $userWithoutCompany = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userWithoutCompany);
        $userWithoutCompany->company()->dissociate();
        $userWithoutCompany->save();

        $userWithCompany = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithCompany);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users(
                hasCompany: {}
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $userWithCompany->id,
                    ],
                ],
            ],
        ]);
    }

    public function testIgnoreNullCondition(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users(
                hasCompany: null
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testWithoutRelationName(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            withoutRelation(
                hasCompany: {
                    column: "id"
                    value: {$user->company_id}
                }
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'withoutRelation' => [
                    [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testOperatorOr(): void
    {
        $users = factory(User::class, 5)->create();
        $this->assertInstanceOf(EloquentCollection::class, $users);
        $firstUser = $users->get(0);
        $this->assertInstanceOf(User::class, $firstUser);
        $thirdUser = $users->get(2);
        $this->assertInstanceOf(User::class, $thirdUser);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            users(
                hasCompany: {
                    OR: [
                        {
                            column: "id"
                            value: {$firstUser->company_id}
                        }
                        {
                            column: "id"
                            value: {$thirdUser->company_id}
                        }
                    ]
                }
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $firstUser->id,
                    ],
                    [
                        'id' => (string) $thirdUser->id,
                    ],
                ],
            ],
        ]);
    }

    public function testWhereHasBelongsToMany(): void
    {
        factory(User::class)->create();

        /** @var Role $role */
        $role = factory(Role::class)->create();

        /** @var User $user */
        $user = factory(User::class)->create();

        $user->roles()->attach($role);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($id: Mixed!) {
            users(
                hasRoles: {
                    column: "id",
                    value: $id
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'id' => $role->getKey(),
        ])->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $user->getKey(),
                    ],
                ],
            ],
        ]);
    }

    public function testWhereHasBelongsToManyWithNestedAndOr(): void
    {
        factory(User::class)->create();

        /** @var Role $role */
        $role = factory(Role::class)->create();

        /** @var User $user */
        $user = factory(User::class)->create();

        $user->roles()->attach($role);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($id: Mixed!) {
            users(
                hasRoles: {
                    AND: [
                        {
                            column: "id",
                            value: $id
                        }
                    ]
                    OR: [
                        {
                            column: "id",
                            value: $id
                        }
                    ]
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'id' => $role->getKey(),
        ])->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $user->getKey(),
                    ],
                ],
            ],
        ]);
    }

    public function testWhereHasBelongsToManyWithQualifiedColumn(): void
    {
        factory(User::class)->create();

        /** @var Role $role */
        $role = factory(Role::class)->create();

        /** @var User $user */
        $user = factory(User::class)->create();

        $user->roles()->attach($role);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($id: Mixed!) {
            users(
                hasRoles: {
                    column: "roles.id",
                    value: $id
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'id' => $role->getKey(),
        ])->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $user->getKey(),
                    ],
                ],
            ],
        ]);
    }

    public function testWhereHasBelongsToManyOrNestedConditions(): void
    {
        $parentWithoutPosts = factory(Category::class)->create();

        $categoryWithParentWithoutPosts = factory(Category::class)->create();
        $categoryWithParentWithoutPosts->parent()->associate($parentWithoutPosts);
        $categoryWithParentWithoutPosts->save();

        $postWithCategoryWithParentWithoutPosts = factory(Post::class)->create();
        $postWithCategoryWithParentWithoutPosts->categories()->attach($categoryWithParentWithoutPosts);

        $parentWithPosts = factory(Category::class)->create();
        $postWithParent = factory(Post::class)->create();
        $postWithParent->categories()->attach($parentWithoutPosts);

        $categoryWithParentWithPosts = factory(Category::class)->create();
        $categoryWithParentWithPosts->parent()->associate($parentWithPosts);
        $categoryWithParentWithPosts->save();

        $postWithCategoryWithParentWithPosts = factory(Post::class)->create();
        $postWithCategoryWithParentWithPosts->categories()->attach($categoryWithParentWithPosts);

        $parentWithFooPosts = factory(Category::class)->create();
        /** @var Post $fooPost */
        $fooPost = factory(Post::class)->make();
        $fooPost->title = 'foo';
        $fooPost->save();
        $fooPost->categories()->attach($parentWithFooPosts);

        $categoryWithParentWithFooPosts = factory(Category::class)->create();
        $categoryWithParentWithFooPosts->parent()->associate($parentWithFooPosts);
        $categoryWithParentWithFooPosts->save();

        $postWithCategoryWithParentWithFooPosts = factory(Post::class)->create();
        $postWithCategoryWithParentWithFooPosts->categories()->attach($categoryWithParentWithFooPosts);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            posts(
                hasCategories: {
                    HAS: {
                        relation: "parent.posts"
                        condition: {
                            column: "title"
                            value: "foo"
                        }
                    }
                }
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'posts' => [
                    [
                        'id' => (string) $postWithCategoryWithParentWithFooPosts->getKey(),
                    ],
                ],
            ],
        ]);
    }

    public function testWhereHasNestedRelationWithDotNotation(): void
    {
        $category1 = factory(Category::class)->create();

        $category2 = factory(Category::class)->create();
        $category2->parent()->associate($category1);
        $category2->save();

        $category3 = factory(Category::class)->create();
        $category3->parent()->associate($category2);
        $category3->save();

        $category4 = factory(Category::class)->create();
        $category4->parent()->associate($category3);
        $category4->save();

        $category5 = factory(Category::class)->create();
        $category5->parent()->associate($category4);
        $category5->save();

        factory(Post::class)->create();

        $post2 = factory(Post::class)->create();
        $post2->categories()->attach($category2);

        $post3 = factory(Post::class)->create();
        $post3->categories()->attach($category3);

        $post4 = factory(Post::class)->create();
        $post4->categories()->attach($category4);

        $post5 = factory(Post::class)->create();
        $post5->categories()->attach($category5);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($categoryId: Mixed!) {
            posts(
                hasCategories: {
                    OR: [
                        {
                            column: "categories.category_id",
                            value: $categoryId
                        },
                        {
                            HAS: {
                                relation: "parent",
                                condition: {
                                    OR: [
                                        {
                                            column: "category_id",
                                            value: $categoryId
                                        },
                                        {
                                            HAS: {
                                                relation: "parent",
                                                condition: {
                                                    column: "category_id",
                                                    value: $categoryId
                                                }
                                            }
                                        }
                                    ]
                                }
                            }
                        },
                    ]
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'categoryId' => $category3->getKey(),
        ])->assertExactJson([
            'data' => [
                'posts' => [
                    [
                        'id' => (string) $post3->getKey(),
                    ],
                    [
                        'id' => (string) $post4->getKey(),
                    ],
                    [
                        'id' => (string) $post5->getKey(),
                    ],
                ],
            ],
        ]);
    }

    public function testWhereConditionsHasNestedTables(): void
    {
        $category1 = factory(Category::class)->create();

        $category2 = factory(Category::class)->create();
        $category2->parent()->associate($category1);
        $category2->save();

        $category3 = factory(Category::class)->create();
        $category3->parent()->associate($category2);
        $category3->save();

        $category4 = factory(Category::class)->create();
        $category4->parent()->associate($category3);
        $category4->save();

        $post = factory(Post::class)->create();
        $post->categories()->attach($category4);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($hasCategories: WhereConditions) {
            posts(hasCategories: $hasCategories) {
                id
                title
                body
                categories {
                    category_id
                    name
                    parent {
                        category_id
                        name
                        parent {
                            category_id
                            name
                            parent {
                                category_id
                                name
                            }
                        }
                    }
                }
            }
        }
        GRAPHQL, [
            'hasCategories' => [
                'HAS' => [
                    'relation' => 'parent.parent.parent',
                    'condition' => [
                        'column' => 'category_id',
                        'value' => $category1->category_id,
                    ],
                ],
            ],
        ])->assertExactJson([
            'data' => [
                'posts' => [
                    [
                        'id' => (string) $post->id,
                        'title' => $post->title,
                        'body' => $post->body,
                        'categories' => [
                            [
                                'category_id' => (string) $category4->category_id,
                                'name' => $category4->name,
                                'parent' => [
                                    'category_id' => (string) $category3->category_id,
                                    'name' => $category3->name,
                                    'parent' => [
                                        'category_id' => (string) $category2->category_id,
                                        'name' => $category2->name,
                                        'parent' => [
                                            'category_id' => (string) $category1->category_id,
                                            'name' => $category1->name,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testWhereHasBelongsToSameTableRelationship(): void
    {
        /** @var Location $parent */
        $parent = factory(Location::class)->create();

        /** @var Location $child */
        $child = factory(Location::class)->make();
        $child->parent()->associate($parent);
        $child->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($hasParent: QueryLocationsHasParentWhereHasConditions) {
            locations(hasParent: $hasParent) {
                id
                parent {
                    id
                }
                children {
                    id
                }
            }
        }
        GRAPHQL, [
            'hasParent' => [
                'column' => 'ID',
                'value' => $parent->id,
            ],
        ])->assertExactJson([
            'data' => [
                'locations' => [
                    [
                        'id' => (string) $child->id,
                        'parent' => [
                            'id' => (string) $parent->id,
                        ],
                        'children' => [],
                    ],
                ],
            ],
        ]);
    }

    public function testWhereHasHasManySameTableRelationship(): void
    {
        /** @var Location $parent */
        $parent = factory(Location::class)->create();

        /** @var Location $child */
        $child = factory(Location::class)->make();
        $child->parent()->associate($parent);
        $child->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($hasChildren: QueryLocationsHasChildrenWhereHasConditions) {
            locations(hasChildren: $hasChildren) {
                id
                parent {
                    id
                }
                children {
                    id
                }
            }
        }
        GRAPHQL, [
            'hasChildren' => [
                'column' => 'ID',
                'value' => $child->id,
            ],
        ])->assertExactJson([
            'data' => [
                'locations' => [
                    [
                        'id' => (string) $parent->id,
                        'parent' => null,
                        'children' => [
                            [
                                'id' => (string) $child->id,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testQualifiesJSONColumnWithDottedPath(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Location {
            id: ID!
        }

        type Query {
            locations(hasChildren: _ @whereHasConditions): [Location!]! @all
        }
        GRAPHQL;

        /** @var Location $parent */
        $parent = factory(Location::class)->create();

        /** @var Location $child */
        $child = factory(Location::class)->make();
        $child->extra = ['a.b' => 'foo'];
        $child->parent()->associate($parent);
        $child->save();

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = self::withoutIdentifierQuotes($query->sql);
        });

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            locations(
                hasChildren: {
                    column: "extra->a.b",
                    value: "foo"
                }
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'locations' => [
                    [
                        'id' => (string) $parent->id,
                    ],
                ],
            ],
        ]);
        $this->assertMatchesRegularExpression('/laravel_reserved_\d+\.extra/', $queries[0]);
    }
}
