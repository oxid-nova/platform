-- A small catalog for the container suite. The module has no write path yet (the bulk import is the next
-- sprint), so the test writes the rows. One file for MySQL and PostgreSQL. Test data only.
INSERT INTO catalog_categories (category_key, parent_key, position) VALUES
    ('test-shoes', NULL, 1), ('test-sneakers', 'test-shoes', 2), ('test-empty', NULL, 3);

INSERT INTO catalog_category_texts (category_id, language, name)
SELECT id, 'en', CONCAT('Category ', category_key) FROM catalog_categories WHERE category_key LIKE 'test-%';
INSERT INTO catalog_category_texts (category_id, language, name)
SELECT id, 'de', 'Schuhe' FROM catalog_categories WHERE category_key = 'test-shoes';

INSERT INTO catalog_products (sku, parent_sku, active, ean, weight_g, tax_class, updated_at) VALUES
    ('TEST-SHOE', NULL, TRUE, NULL, NULL, 'standard', '2026-12-01 10:00:00'),
    ('TEST-SHOE-42', 'TEST-SHOE', TRUE, '4006381333931', 850, 'standard', '2026-12-02 10:00:00'),
    ('TEST-SHOE-43', 'TEST-SHOE', TRUE, '4006381333948', 870, 'standard', '2026-12-03 10:00:00'),
    ('TEST-SOCK', NULL, FALSE, NULL, NULL, NULL, '2026-12-04 10:00:00'),
    ('TEST-LACES', NULL, TRUE, NULL, 20, 'standard', '2026-12-05 10:00:00');

INSERT INTO catalog_product_texts (product_id, language, name, description)
SELECT id, 'en', CONCAT('Product ', sku), CASE WHEN sku <> 'TEST-SOCK' THEN CONCAT('The product ', sku, '.') END
FROM catalog_products WHERE sku LIKE 'TEST-%';
INSERT INTO catalog_product_texts (product_id, language, name, description)
SELECT id, 'de', 'Schuh, Größe 42', NULL FROM catalog_products WHERE sku = 'TEST-SHOE-42';

INSERT INTO catalog_product_attributes (product_id, name, value)
SELECT id, 'size', '42' FROM catalog_products WHERE sku = 'TEST-SHOE-42';
INSERT INTO catalog_product_attributes (product_id, name, value)
SELECT id, 'colors', '["black","white"]' FROM catalog_products WHERE sku = 'TEST-SHOE-42';

INSERT INTO catalog_product_media (product_id, position, url)
SELECT id, 1, 'https://media.example/shoe-42.jpg' FROM catalog_products WHERE sku = 'TEST-SHOE-42';
INSERT INTO catalog_product_media (product_id, position, url)
SELECT id, 2, 'https://media.example/shoe-42-side.jpg' FROM catalog_products WHERE sku = 'TEST-SHOE-42';

INSERT INTO catalog_product_categories (product_id, category_id)
SELECT p.id, c.id FROM catalog_products p, catalog_categories c
WHERE p.sku IN ('TEST-SHOE', 'TEST-SHOE-42', 'TEST-SHOE-43') AND c.category_key = 'test-shoes';
INSERT INTO catalog_product_categories (product_id, category_id)
SELECT p.id, c.id FROM catalog_products p, catalog_categories c
WHERE p.sku = 'TEST-SHOE-42' AND c.category_key = 'test-sneakers';
