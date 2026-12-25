<?php
/**
 * Minimal WooCommerce product double for pure unit tests only.
 * Integration tests use the real WooCommerce classes.
 */

declare(strict_types=1);

if (!class_exists('WC_Product')) {
    class WC_Product
    {
        /** @var array<string, mixed> */
        private array $data;

        /** @param array<string, mixed> $data */
        public function __construct(array $data = [])
        {
            $this->data = array_merge([
                'id' => 101,
                'parent_id' => 0,
                'name' => 'Unit Test Product',
                'types' => ['simple'],
                'price' => '120000',
                'regular_price' => '150000',
                'image_id' => 0,
                'in_stock' => true,
                'sku' => 'UT-1',
                'permalink' => 'https://example.test/product/unit-test-product/',
            ], $data);
        }

        public function get_id(): int
        {
            return (int) $this->data['id'];
        }

        public function get_parent_id(): int
        {
            return (int) $this->data['parent_id'];
        }

        public function get_name(): string
        {
            return (string) $this->data['name'];
        }

        public function is_type(string $type): bool
        {
            return in_array($type, (array) $this->data['types'], true);
        }

        public function get_price(): string
        {
            return (string) $this->data['price'];
        }

        public function get_regular_price(string $context = 'view'): string
        {
            return (string) $this->data['regular_price'];
        }

        public function get_image_id(): int
        {
            return (int) $this->data['image_id'];
        }

        public function is_in_stock(): bool
        {
            return (bool) $this->data['in_stock'];
        }

        public function get_sku(): string
        {
            return (string) $this->data['sku'];
        }

        public function get_permalink(): string
        {
            return (string) $this->data['permalink'];
        }
    }
}
