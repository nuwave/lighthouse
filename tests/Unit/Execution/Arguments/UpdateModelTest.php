<?php declare(strict_types=1);

namespace Tests\Unit\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Nuwave\Lighthouse\Execution\Arguments\Argument;
use Nuwave\Lighthouse\Execution\Arguments\ArgumentSet;
use Nuwave\Lighthouse\Execution\Arguments\UpdateModel;
use PHPUnit\Framework\Assert;
use Tests\TestCase;
use Tests\Utils\Models\CustomPrimaryKey;

final class UpdateModelTest extends TestCase
{
    public function testThrowsWhenBothIdAndCustomPrimaryKeyDiffer(): void
    {
        $args = $this->makeArgs([
            'id' => '1',
            'custom_primary_key_id' => '2',
        ]);

        $called = false;
        $updateModel = new UpdateModel(static function () use (&$called): void {
            $called = true;

            throw new \LogicException('Previous resolver must not be called.');
        });

        $this->expectException(Error::class);
        $this->expectExceptionMessage(UpdateModel::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);

        try {
            $updateModel(new CustomPrimaryKey(), $args);
        } finally {
            $this->assertFalse($called);
        }
    }

    public function testThrowsWhenCustomPrimaryKeyHasDifferentFormThanId(): void
    {
        $args = $this->makeArgs([
            'id' => 1,
            'custom_primary_key_id' => '01',
        ]);

        $updateModel = new UpdateModel(static function (): void {
            throw new \LogicException('Previous resolver must not be called.');
        });

        $this->expectException(Error::class);
        $this->expectExceptionMessage(UpdateModel::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);

        $updateModel(new CustomPrimaryKey(), $args);
    }

    public function testThrowsWhenBothIdAndCustomPrimaryKeyDifferFromFoundModelKey(): void
    {
        $found = new CustomPrimaryKey();
        $found->custom_primary_key_id = 1;

        $model = $this->makeModelFinding('01', $found);
        $args = $this->makeArgs([
            'id' => '01',
            'custom_primary_key_id' => '01',
        ]);

        $updateModel = new UpdateModel(static function (): void {
            throw new \LogicException('Previous resolver must not be called.');
        });

        $this->expectException(Error::class);
        $this->expectExceptionMessage(UpdateModel::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);

        $updateModel($model, $args);
    }

    public function testThrowsWhenCustomPrimaryKeyIsNullAlongsideId(): void
    {
        $args = $this->makeArgs([
            'id' => '1',
            'custom_primary_key_id' => null,
        ]);

        $updateModel = new UpdateModel(static function (): void {
            throw new \LogicException('Previous resolver must not be called.');
        });

        $this->expectException(Error::class);
        $this->expectExceptionMessage(UpdateModel::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);

        $updateModel(new CustomPrimaryKey(), $args);
    }

    public function testThrowsWhenIdIsNullAlongsideCustomPrimaryKey(): void
    {
        $args = $this->makeArgs([
            'id' => null,
            'custom_primary_key_id' => '1',
        ]);

        $updateModel = new UpdateModel(static function (): void {
            throw new \LogicException('Previous resolver must not be called.');
        });

        $this->expectException(Error::class);
        $this->expectExceptionMessage(UpdateModel::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);

        $updateModel(new CustomPrimaryKey(), $args);
    }

    public function testThrowsWhenCustomPrimaryKeyIsBooleanTrueAlongsideIntegerOne(): void
    {
        $args = $this->makeArgs([
            'id' => 1,
            'custom_primary_key_id' => true,
        ]);

        $updateModel = new UpdateModel(static function (): void {
            throw new \LogicException('Previous resolver must not be called.');
        });

        $this->expectException(Error::class);
        $this->expectExceptionMessage(UpdateModel::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);

        $updateModel(new CustomPrimaryKey(), $args);
    }

    public function testPullsBothIdAndCustomPrimaryKeyWhenTheyMatch(): void
    {
        $found = new CustomPrimaryKey();
        $found->custom_primary_key_id = 1;

        $model = $this->makeModelFinding('1', $found);
        $args = $this->makeArgs([
            'id' => '1',
            'custom_primary_key_id' => 1,
            'user_id' => 5,
        ]);

        $passedModel = null;
        $passedArgs = null;
        $updateModel = new UpdateModel(static function (Model $resolvedModel, ArgumentSet $resolvedArgs) use (&$passedModel, &$passedArgs): Model {
            $passedModel = $resolvedModel;
            $passedArgs = $resolvedArgs;

            return $resolvedModel;
        });

        $result = $updateModel($model, $args);

        $this->assertSame($found, $result);
        $this->assertSame($found, $passedModel);
        $this->assertInstanceOf(ArgumentSet::class, $passedArgs);
        $this->assertSame(['user_id'], array_keys($passedArgs->arguments));
    }

    /** @param  array<string, mixed>  $values */
    protected function makeArgs(array $values): ArgumentSet
    {
        $argumentSet = new ArgumentSet();
        foreach ($values as $name => $value) {
            $argument = new Argument();
            $argument->value = $value;
            $argumentSet->arguments[$name] = $argument;
        }

        return $argumentSet;
    }

    protected function makeModelFinding(mixed $expectedId, CustomPrimaryKey $found): Model
    {
        $mockBuilder = \Mockery::mock(Builder::class);
        $mockBuilder->shouldReceive('findOrFail')
            ->once()
            ->with($expectedId)
            ->andReturn($found);

        $model = new class extends Model {
            protected $primaryKey = 'custom_primary_key_id';

            protected ?Builder $mockBuilder = null;

            public function setMockBuilder(Builder $mockBuilder): void
            {
                $this->mockBuilder = $mockBuilder;
            }

            public function newQuery(): Builder
            {
                Assert::assertInstanceOf(Builder::class, $this->mockBuilder);

                return $this->mockBuilder;
            }
        };
        $model->setMockBuilder($mockBuilder);

        return $model;
    }
}
