<?php declare(strict_types=1);

namespace Tests\Unit\Subscriptions;

use Illuminate\Contracts\Debug\ExceptionHandler as LaravelExceptionHandler;
use Nuwave\Lighthouse\Subscriptions\ExceptionHandler;
use Tests\TestCase;

final class ExceptionHandlerTest extends TestCase
{
    public function testReportsAuthError(): void
    {
        $exception = new \Exception('auth');
        $this->expectReport($exception);

        (new ExceptionHandler())->handleAuthError($exception);
    }

    public function testReportsBroadcastError(): void
    {
        $exception = new \Exception('broadcast');
        $this->expectReport($exception);

        (new ExceptionHandler())->handleBroadcastError($exception);
    }

    private function expectReport(\Exception $exception): void
    {
        $laravelExceptionHandler = $this->createMock(LaravelExceptionHandler::class);
        $laravelExceptionHandler->expects($this->once())
            ->method('report')
            ->with($exception);
        $this->app->instance(LaravelExceptionHandler::class, $laravelExceptionHandler);
    }
}
