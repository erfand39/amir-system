-- Fresh installation only. Import once after 01_schema.sql.
-- Reference lists are editable. The catalog and inventory start empty.
SET NAMES utf8mb4;
START TRANSACTION;
INSERT INTO categories (id,title,slug,meta_json) VALUES
('cat-speakers','باند و کامپوننت (Speakers)','speakers','{}'),
('cat-headunits','ضبط و پخش (Head Units)','headunits','{}'),
('cat-amps','آمپلی‌فایر (Amplifiers)','amps','{}'),
('cat-subwoofers','ساب‌ووفر (Subwoofers)','subwoofers','{}'),
('cat-wiring','سیم‌کشی و اکسسوری (Wiring)','wiring','{}'),
('cat-damping','عایق صوتی و دمپینگ','damping','{}'),
('cat-dsp','پروسسور و DSP','dsp','{}'),
('cat-packages','پکیج‌های سیستم صوتی','packages','{}');
INSERT INTO brands (id,title,slug,meta_json) VALUES
('brand-pioneer','پایونیر (Pioneer)','pioneer','{}'),
('brand-sony','سونی (Sony)','sony','{}'),
('brand-jbl','جی‌بی‌ال (JBL)','jbl','{}'),
('brand-kenwood','کنوود (Kenwood)','kenwood','{}'),
('brand-hertz','هرتز (Hertz)','hertz','{}'),
('brand-alpine','آلپاین (Alpine)','alpine','{}'),
('brand-taramps','تارامپس (Taramps)','taramps','{}'),
('brand-focal','فوکال (Focal)','focal','{}'),
('brand-tttechnology','تی تی تکنولوژی (TT Technology)','tttechnology','{}');
INSERT INTO vehicles (id,title,slug,meta_json) VALUES
('v-206','پژو ۲۰۶','v-206','{}'),
('v-207','پژو ۲۰۷','v-207','{}'),
('v-pars','پژو پارس','v-pars','{}'),
('v-samand','سمند','v-samand','{}'),
('v-dena','دنا','v-dena','{}'),
('v-tara','تارا','v-tara','{}'),
('v-quick','کوییک','v-quick','{}'),
('v-pride','پراید','v-pride','{}'),
('v-saina','ساینا','v-saina','{}'),
('v-tiba','تیبا','v-tiba','{}'),
('v-haima','هایما','v-haima','{}'),
('v-corolla','تویوتا کرولا','v-corolla','{}'),
('v-accent','هیوندای اکسنت','v-accent','{}'),
('v-cerato','کیا سراتو','v-cerato','{}');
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
COMMIT;
