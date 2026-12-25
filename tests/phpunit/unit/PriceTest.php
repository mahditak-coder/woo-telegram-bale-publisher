<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Price;

final class PriceTest extends TestCase
{
    public function testValidSalePriceComputesDiscount(): void
    {
        $product = new \WC_Product(['price' => '120000', 'regular_price' => '150000']);
        $result = Price::forProduct($product);
        $this->assertTrue($result['ok']);
        $this->assertSame(120000.0, $result['price']);
        $this->assertSame(150000.0, $result['regular']);
        $this->assertSame(20, $result['discount_percent']);
        $this->assertTrue($result['is_on_sale']);
        $this->assertNotSame('', $result['formatted']);
        $this->assertNotSame('', $result['regular_formatted']);
    }

    public function testRegularPriceWithoutDiscount(): void
    {
        $product = new \WC_Product(['price' => '50000', 'regular_price' => '50000']);
        $result = Price::forProduct($product);
        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['discount_percent']);
        $this->assertFalse($result['is_on_sale']);
        $this->assertSame('', $result['regular_formatted']);
    }

    public function testVariableProductIsRejected(): void
    {
        $product = new \WC_Product(['types' => ['variable'], 'price' => '1000']);
        $result = Price::forProduct($product);
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['error']);
    }

    public function testEmptyOrInvalidPriceIsRejected(): void
    {
        foreach (['', 'abc', '-5'] as $raw) {
            $product = new \WC_Product(['price' => $raw, 'regular_price' => $raw]);
            $result = Price::forProduct($product);
            $this->assertFalse($result['ok'], 'price ' . var_export($raw, true) . ' must be rejected');
            $this->assertNotEmpty($result['error']);
        }
    }

    public function testFreePriceIsValidButNotOnSale(): void
    {
        $product = new \WC_Product(['price' => '0', 'regular_price' => '0']);
        $result = Price::forProduct($product);
        $this->assertTrue($result['ok']);
        $this->assertSame(0.0, $result['price']);
        $this->assertFalse($result['is_on_sale']);
    }

    public function testNonProductObjectIsRejected(): void
    {
        $result = Price::forProduct(new \stdClass());
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['error']);
    }

    public function testVariationUsesItsOwnPrice(): void
    {
        $variation = new \WC_Product(['id' => 202, 'parent_id' => 101, 'types' => ['variation'], 'price' => '80000', 'regular_price' => '100000']);
        $result = Price::forProduct($variation);
        $this->assertTrue($result['ok']);
        $this->assertSame(80000.0, $result['price']);
        $this->assertSame(20, $result['discount_percent']);
    }
}
