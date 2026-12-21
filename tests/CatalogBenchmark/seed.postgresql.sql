-- 20,000 categories and 2,000,000 products for CatalogReadBench (the volume of open item O-07 of the
-- architecture document). Each product has one text, one attribute, one media entry and one category;
-- each category has 100 products. The update times are 10 seconds apart. Test data only.
INSERT INTO catalog_categories (category_key, parent_key, position)
SELECT 'bench-' || i, CASE WHEN i > 100 THEN 'bench-' || (i % 100 + 1) END, i FROM generate_series(1, 20000) AS i;

INSERT INTO catalog_category_texts (category_id, language, name)
SELECT id, 'en', 'Category ' || category_key FROM catalog_categories WHERE category_key LIKE 'bench-%';

INSERT INTO catalog_products (sku, parent_sku, active, ean, weight_g, tax_class, updated_at)
SELECT 'BENCH-' || i, NULL, TRUE, lpad(i::text, 13, '0'), 100 + i % 900, 'standard',
       timestamp '2026-01-01 00:00:00' + i * interval '10 seconds'
FROM generate_series(1, 2000000) AS i;

INSERT INTO catalog_product_texts (product_id, language, name, description)
SELECT id, 'en', 'Product ' || sku, 'The product ' || sku || ' of the benchmark.'
FROM catalog_products WHERE sku LIKE 'BENCH-%';

INSERT INTO catalog_product_attributes (product_id, name, value)
SELECT id, 'size', (id % 50)::text FROM catalog_products WHERE sku LIKE 'BENCH-%';

INSERT INTO catalog_product_media (product_id, position, url)
SELECT id, 1, 'https://media.example/' || sku || '.jpg' FROM catalog_products WHERE sku LIKE 'BENCH-%';

INSERT INTO catalog_product_categories (product_id, category_id)
SELECT p.id, c.id FROM catalog_products p
JOIN catalog_categories c ON c.category_key = 'bench-' || (p.id % 20000 + 1)
WHERE p.sku LIKE 'BENCH-%';

-- A bulk load leaves the tables without statistics until the next automatic analysis. An installation in
-- operation has them.
ANALYZE catalog_categories;
ANALYZE catalog_category_texts;
ANALYZE catalog_products;
ANALYZE catalog_product_texts;
ANALYZE catalog_product_attributes;
ANALYZE catalog_product_media;
ANALYZE catalog_product_categories;

SELECT 'seeded products: ' || COUNT(*) FROM catalog_products WHERE sku LIKE 'BENCH-%';
SELECT 'seeded categories: ' || COUNT(*) FROM catalog_categories WHERE category_key LIKE 'bench-%';
SELECT 'seeded assignments: ' || COUNT(*) FROM catalog_product_categories;
