-- 20,000 categories and 2,000,000 products for CatalogReadBench (the volume of open item O-07 of the
-- architecture document). Each product has one text, one attribute, one media entry and one category;
-- each category has 100 products. The update times are 10 seconds apart. Test data only.
SET SESSION cte_max_recursion_depth = 2000001;

INSERT INTO catalog_categories (category_key, parent_key, position)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 20000)
SELECT CONCAT('bench-', i), CASE WHEN i > 100 THEN CONCAT('bench-', i MOD 100 + 1) END, i FROM numbers;

INSERT INTO catalog_category_texts (category_id, language, name)
SELECT id, 'en', CONCAT('Category ', category_key) FROM catalog_categories WHERE category_key LIKE 'bench-%';

INSERT INTO catalog_products (sku, parent_sku, active, ean, weight_g, tax_class, updated_at)
WITH RECURSIVE numbers (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM numbers WHERE i < 2000000)
SELECT CONCAT('BENCH-', i), NULL, TRUE, LPAD(i, 13, '0'), 100 + i MOD 900, 'standard',
       TIMESTAMP '2026-01-01 00:00:00' + INTERVAL (i * 10) SECOND FROM numbers;

INSERT INTO catalog_product_texts (product_id, language, name, description)
SELECT id, 'en', CONCAT('Product ', sku), CONCAT('The product ', sku, ' of the benchmark.')
FROM catalog_products WHERE sku LIKE 'BENCH-%';

INSERT INTO catalog_product_attributes (product_id, name, value)
SELECT id, 'size', id MOD 50 FROM catalog_products WHERE sku LIKE 'BENCH-%';

INSERT INTO catalog_product_media (product_id, position, url)
SELECT id, 1, CONCAT('https://media.example/', sku, '.jpg') FROM catalog_products WHERE sku LIKE 'BENCH-%';

INSERT INTO catalog_product_categories (product_id, category_id)
SELECT p.id, c.id FROM catalog_products p
JOIN catalog_categories c ON c.category_key = CONCAT('bench-', p.id MOD 20000 + 1)
WHERE p.sku LIKE 'BENCH-%';

-- A bulk load leaves the tables with statistics of a part of the rows. An installation in operation has them.
ANALYZE TABLE catalog_categories, catalog_category_texts, catalog_products, catalog_product_texts,
    catalog_product_attributes, catalog_product_media, catalog_product_categories;

SELECT CONCAT('seeded products: ', COUNT(*)) FROM catalog_products WHERE sku LIKE 'BENCH-%';
SELECT CONCAT('seeded categories: ', COUNT(*)) FROM catalog_categories WHERE category_key LIKE 'bench-%';
SELECT CONCAT('seeded assignments: ', COUNT(*)) FROM catalog_product_categories;
