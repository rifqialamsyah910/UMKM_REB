-- Sync BGBH menu from local umkm_ecommerce_v0.0; preserves orders and other tables.
START TRANSACTION;
INSERT INTO categories (id, name, slug, created_at) VALUES
(3,'Paket Hemat','paket-hemat','2026-09-27 14:28:56'),
(4,'Minuman','minuman','2026-09-27 14:28:56'),
(5,'Tambahan / Extra Topping','tambahan-extra-topping','2026-09-27 14:28:56'),
(6,'Makanan','makanan','2026-10-07 20:40:50')
ON DUPLICATE KEY UPDATE name=VALUES(name), slug=VALUES(slug), created_at=VALUES(created_at);

INSERT INTO products (id, category_id, name, slug, description, price, stock, low_stock_threshold, sort_order, image, is_active, created_at, updated_at) VALUES
(11,6,'Bebek Goreng Tanpa Nasi','peceld','Bebek Goreng Tanpa Nasi',27000.00,10,5,5,'product_20261002_063947_0afbb1c782e43920.jpg',1,'2026-09-27 18:04:39','2026-10-07 21:04:18'),
(12,6,'Nasi Bebek Goreng','q','Nasi Bebek Goreng',29000.00,10,5,4,'product_20261002_063827_942d640680b5f0a0.jpg',1,'2026-09-27 18:05:49','2026-10-07 21:04:18'),
(15,3,'Paket Hemat Nasi Bebek + Es Teh','paket-hemat-nasi-bebek-es-teh','',32000.00,9,5,1,'product_20261007_155142_c36e8e7acdf2671f.jpg',1,'2026-10-07 20:51:42','2026-10-08 12:50:32'),
(16,3,'Paket Hemat Nasi Ayam + Es Teh','paket-hemat-nasi-ayam-es-teh','',30000.00,10,5,3,'product_20261007_155304_d4b57d7248a76ffa.jpg',1,'2026-10-07 20:53:04','2026-10-07 21:04:18'),
(17,3,'Paket Hemat Nasi Ayam + Es Jeruk','paket-hemat-nasi-ayam-es-jeruk','',35000.00,10,5,2,'product_20261007_155346_88524c7a386d905f.jpg',1,'2026-10-07 20:53:46','2026-10-08 12:50:32'),
(18,4,'Es Teh Manis','es-teh-manis','',8000.00,7,5,15,'product_20261007_155544_84f45b2a4e27468c.jpg',1,'2026-10-07 20:55:44','2026-10-07 21:42:09'),
(19,4,'Lemon Tea','lemon-tea','',10000.00,9,5,13,'product_20261007_155630_76ce5680c78f30c5.jpg',1,'2026-10-07 20:56:30','2026-10-07 23:32:03'),
(20,4,'Peach Tea','peach-tea','',10000.00,8,5,14,'product_20261007_155656_56963908e647fe92.jpg',1,'2026-10-07 20:56:56','2026-11-25 21:42:05'),
(21,4,'Es Teler','es-teler','',15000.00,10,5,12,'product_20261007_155738_ed71cf161f95f584.jpg',1,'2026-10-07 20:57:38','2026-10-07 21:42:09'),
(22,6,'Nasi Ayam Goreng','nasi-ayam-goreng','',26700.00,9,5,8,'product_20261007_155900_2f0bfc39758774fc.jpg',1,'2026-10-07 20:59:00','2026-11-16 23:02:28'),
(23,6,'Ayam Goreng Tanpa Nasi','ayam-goreng-tanpa-nasi','',22000.00,9,5,9,'product_20261007_155928_da9e35495fbc560d.jpg',1,'2026-10-07 20:59:28','2026-10-07 22:15:20'),
(24,6,'Nasi Ayam Bakar','nasi-ayam-bakar','',28000.00,7,5,10,'product_20261007_160358_b2b4f0dbe8feb852.jpg',1,'2026-10-07 21:03:58','2026-11-11 23:15:45'),
(25,6,'Ayam Bakar Tanpa Nasi','ayam-bakar-tanpa-nasi','',25000.00,10,5,11,'product_20261007_160519_7a036d39ee0b2e79.jpg',1,'2026-10-07 21:05:19','2026-10-07 21:42:09'),
(26,5,'Bebek Goreng','bebek-goreng','Ekstra Toping / tambahan',15000.00,10,5,1,NULL,1,'2026-10-07 21:06:57','2026-10-07 21:43:37'),
(27,5,'Ayam Goreng','ayam-goreng','Ekstra Toping / tambahan',15000.00,8,5,3,NULL,1,'2026-10-07 21:07:20','2026-10-07 21:43:41'),
(28,5,'Ayam Bakar','ayam-bakar','Ekstra Toping / tambahan',16000.00,10,5,4,NULL,1,'2026-10-07 21:07:36','2026-10-07 21:43:37'),
(29,5,'Nasi Putih','nasi-putih','',6500.00,6,5,5,NULL,1,'2026-10-07 21:07:56','2026-10-07 21:43:37'),
(30,5,'Bumbu Hitam','bumbu-hitam','Ekstra Toping / tambahan',6500.00,10,5,6,NULL,1,'2026-10-07 21:08:15','2026-10-07 21:43:37'),
(31,5,'Sambel','sambel','Ekstra Toping / tambahan',6500.00,7,5,7,NULL,1,'2026-10-07 21:08:32','2026-10-07 23:32:03'),
(32,5,'Tahu','tahu','Ekstra Toping / tambahan',6500.00,10,5,8,NULL,1,'2026-10-07 21:08:47','2026-10-07 21:43:37'),
(33,5,'Lalapan','lalapan','Ekstra Toping / tambahan',6500.00,10,5,9,NULL,1,'2026-10-07 21:09:02','2026-10-07 21:43:37'),
(34,6,'Nasi Bebek Rica-Rica','nasi-bebek-rica-rica','',32000.00,10,5,7,'product_20261007_164058_a24a008ab2746adc.jpg',1,'2026-10-07 21:40:58','2026-10-07 21:42:15'),
(35,6,'Bebek Rica-Rica Tanpa Nasi','bebek-rica-rica-tanpa-nasi','',27500.00,10,5,6,'product_20261007_164135_f0a74b00f3779ca7.jpg',1,'2026-10-07 21:41:35','2026-10-07 21:42:15'),
(36,5,'Bebek Rica-Rica','bebek-rica-rica','Ekstra Toping / tambahan',17000.00,10,5,2,NULL,1,'2026-10-07 21:43:21','2026-10-07 21:43:41')
ON DUPLICATE KEY UPDATE category_id=VALUES(category_id), name=VALUES(name), slug=VALUES(slug), description=VALUES(description), price=VALUES(price), stock=VALUES(stock), low_stock_threshold=VALUES(low_stock_threshold), sort_order=VALUES(sort_order), image=VALUES(image), is_active=VALUES(is_active), created_at=VALUES(created_at), updated_at=VALUES(updated_at);

UPDATE products SET is_active=0 WHERE id NOT IN (11,12,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,31,32,33,34,35,36);
COMMIT;
