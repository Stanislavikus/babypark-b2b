<?php

namespace App\Console\Commands;

use App\Services\Catalog\Exceptions\MagentoTestAttributeFillException;
use App\Services\Catalog\MagentoTestAttributeFillService;
use Illuminate\Console\Command;
use Throwable;

final class FillTestAttributesCommand extends Command
{
    protected $signature = 'catalog:fill-test-attributes {--set=} {--sku-prefix=} {--dry-run} {--apply}';

    protected $description = 'Fill required product-type fields with test values for Magento attribute-set QA products.';

    public function handle(MagentoTestAttributeFillService $service): int
    {
        $setName = (string) $this->option('set');
        $skuPrefix = (string) $this->option('sku-prefix');

        if ($setName === '' || $skuPrefix === '') {
            $this->error('Both --set and --sku-prefix are required.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        if ($this->option('dry-run')) {
            $apply = false;
        }

        try {
            $result = $service->run($setName, $skuPrefix, $apply);
        } catch (MagentoTestAttributeFillException) {
            $this->line('products_found=0');
            $this->line('products_changed=0');
            $this->line('products_skipped=0');
            $this->line('fields_filled=0');
            $this->line('fields_unfillable=0');
            $this->line('variants_found=0');
            $this->line('variant_fields_filled=0');
            $this->line('variant_fields_unfillable=0');
            $this->line('variant_skus_assigned=0');
            $this->line('variant_skus_skipped=0');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('catalog:fill-test-attributes failed.');

            return self::FAILURE;
        }

        $this->line('products_found='.$result['products_found']);
        $this->line('products_changed='.$result['products_changed']);
        $this->line('products_skipped='.$result['products_skipped']);
        $this->line('fields_filled='.$result['fields_filled']);
        $this->line('fields_unfillable='.$result['fields_unfillable']);
        $this->line('variants_found='.$result['variants_found']);
        $this->line('variant_fields_filled='.$result['variant_fields_filled']);
        $this->line('variant_fields_unfillable='.$result['variant_fields_unfillable']);
        $this->line('variant_skus_assigned='.$result['variant_skus_assigned']);
        $this->line('variant_skus_skipped='.$result['variant_skus_skipped']);

        return self::SUCCESS;
    }
}
