<?php

namespace Tests\Unit\Sources\Odoo;

use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooIntakeQueueServiceConcurrencyTest extends TestCase
{
    #[Test]
    public function translate_concurrency_exception_maps_mysql_deadlock_to_retry_message(): void
    {
        $exception = new QueryException(
            'mysql',
            'update source_records set product_id = ? where id = ?',
            [1, 2],
            new \PDOException('SQLSTATE[40001]: Deadlock', 1213),
        );
        $exception->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

        $translated = OdooIntakeQueueService::translateConcurrencyException($exception);

        $this->assertInstanceOf(OdooIntakeValidationException::class, $translated);
        $this->assertSame(__('odoo.intake.errors.concurrent_retry'), $translated->getMessage());
    }

    #[Test]
    public function translate_concurrency_exception_leaves_other_driver_codes_untouched(): void
    {
        $exception = new QueryException(
            'mysql',
            'insert into source_records (product_id) values (null)',
            [],
            new \PDOException('SQLSTATE[23000]: Column cannot be null', 1048),
        );
        $exception->errorInfo = ['23000', 1048, "Column 'product_id' cannot be null"];

        $this->assertNull(OdooIntakeQueueService::translateConcurrencyException($exception));
    }
}
