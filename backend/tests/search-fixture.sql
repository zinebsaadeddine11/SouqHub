USE souqhub_search_test;
SET @seller = (SELECT id FROM users WHERE email='sanaa@souqhub.test' LIMIT 1);
SET @category = (SELECT id FROM categories WHERE slug='home-living' LIMIT 1);
INSERT INTO products (seller_id,category_id,name,description,active,created_at,updated_at)
WITH RECURSIVE digits AS (SELECT 0 AS n UNION ALL SELECT n+1 FROM digits WHERE n<9)
SELECT @seller,@category,CONCAT('Benchmark ceramic product ',numbers.n),'Synthetic search benchmark',1,NOW(),NOW()
FROM (SELECT a.n+10*b.n+100*c.n+1000*d.n+10000*e.n+100000*f.n AS n FROM digits a CROSS JOIN digits b CROSS JOIN digits c CROSS JOIN digits d CROSS JOIN digits e CROSS JOIN digits f) numbers
WHERE numbers.n<400000 ORDER BY numbers.n;
INSERT INTO variants(product_id,sku,price_centimes,stock_physical,stock_reserved,created_at,updated_at)
SELECT id,CONCAT('PERF-',id),10000+(id MOD 10000),10,0,NOW(),NOW() FROM products WHERE name LIKE 'Benchmark ceramic product %' ORDER BY id;
