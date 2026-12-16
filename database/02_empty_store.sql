-- Fresh production installation only. Run after 01_schema.sql instead of 02_catalog.sql.
-- One atomic INSERT, with no updates to existing settings and no demo records.
SET NAMES utf8mb4;
INSERT INTO settings (id,value) VALUES
('database_pack_version','"1.4.0"'),
('schema_version','6'),
('store','{
  "name":"امیر سیستم",
  "tagline":"صدای بهتر، انتخاب دقیق‌تر",
  "about":"فروشگاه تجهیزات صوتی خودرو",
  "phone":"","email":"","address":"","hours":"",
  "latitude":null,"longitude":null,
  "checkout_paused":true,
  "shipping_mode":"flat","shipping_fee":0,"free_shipping_from":0,
  "installation_free_from":0,"cod_enabled":false,"transfer_enabled":false,
  "currency_rate":188000
}');
