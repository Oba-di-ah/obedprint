-- ObedPrint SAMPLE DATA. NOTHING HERE IS CONFIRMED BUSINESS INFORMATION.
-- All prices, products, services and policy values are placeholders for development and
-- must be replaced by the shop owner through the admin dashboard before launch.
SET NAMES utf8mb4;

INSERT INTO settings (setting_key, setting_value, description, is_public) VALUES
 ('shop_name',          'ObedPrint', 'Business display name', 1),
 ('shop_tagline',       'Online printing and stationery ordering', 'Short tagline shown on the home page', 1),
 ('shop_address',       '', 'Shop address (blank until confirmed)', 1),
 ('shop_phone',         '', 'Shop phone number (blank until confirmed)', 1),
 ('shop_whatsapp',      '', 'Shop WhatsApp number (optional)', 1),
 ('shop_email',         '', 'Shop contact email (blank until confirmed)', 1),
 ('opening_hours',      '', 'Opening hours text (blank until confirmed)', 1),
 ('collection_policy',  '', 'Collection and pay-at-shop policy text shown to customers', 1),
 ('turnaround_info',    '', 'Turnaround time information (blank until confirmed)', 1),
 ('currency_symbol',    'D', 'Currency symbol shown before amounts (dalasi in the documentation)', 1),
 ('order_ref_prefix',   'OP', 'Prefix for generated order reference numbers', 0),
 ('max_upload_mb',      '5', 'SAMPLE: maximum upload size in MB (to be confirmed with the owner)', 1),
 ('allowed_extensions', 'pdf,docx,jpg,jpeg,png', 'SAMPLE: accepted upload formats, comma separated (to be confirmed)', 1),
 ('stock_policy',       'submission', 'When stock is deducted: "submission" or "confirmation" (to be confirmed)', 0),
 ('payment_methods',    'Cash,Other', 'Manual payment methods staff may record, comma separated', 0),
 ('file_retention_days','', 'File retention in days (blank = not decided; nothing is auto-deleted)', 0);

INSERT INTO paper_sizes (code, label, sort_order) VALUES ('A4','A4',1), ('A3','A3',2);

INSERT INTO services (service_name, description, category, sort_order) VALUES
 ('Document printing', 'Upload a document and choose your print options. (Sample description - confirm with shop.)', 'printing', 1),
 ('Photocopying',      'Black-and-white or colour photocopying. (Sample description - confirm with shop.)', 'photocopying', 2);

-- SAMPLE PRICES ONLY (NOT REAL). Set real prices in Admin > Services & pricing.
INSERT INTO price_rules (service_id, paper_size_id, colour_mode, sides, price_basis, unit_price, min_charge, effective_from) VALUES
 (1, 1, 'bw',     'single', 'page', 1.00, 0.00, CURDATE()),
 (1, 1, 'bw',     'double', 'page', 0.80, 0.00, CURDATE()),
 (1, 1, 'colour', 'single', 'page', 5.00, 0.00, CURDATE()),
 (1, 1, 'colour', 'double', 'page', 4.00, 0.00, CURDATE()),
 (1, 2, 'bw',     'single', 'page', 2.00, 0.00, CURDATE()),
 (2, 1, 'bw',     'single', 'page', 1.00, 0.00, CURDATE());

INSERT INTO finishing_options (name, description, charge_type, charge, sort_order) VALUES
 ('Binding',    'Sample finishing option - confirm with shop.', 'per_copy', 10.00, 1),
 ('Lamination', 'Sample finishing option - confirm with shop.', 'per_copy', 8.00, 2);

INSERT INTO product_categories (name, sort_order) VALUES
 ('Exercise books and notebooks',1), ('Pens, pencils and drawing',2), ('Paper and envelopes',3), ('Files and folders',4);

INSERT INTO products (category_id, sku, product_name, description, unit_price, stock_qty, low_stock_threshold) VALUES
 (1,'SAMPLE-001','Sample exercise book',  'Sample product - replace with the real catalogue.', 15.00, 40, 10),
 (2,'SAMPLE-002','Sample ballpoint pen',  'Sample product - replace with the real catalogue.',  5.00, 100, 20),
 (2,'SAMPLE-003','Sample pencil',         'Sample product - replace with the real catalogue.',  3.00,  3, 10),
 (3,'SAMPLE-004','Sample A4 paper ream',  'Sample product - replace with the real catalogue.', 250.00, 0,  5),
 (4,'SAMPLE-005','Sample document wallet','Sample product - replace with the real catalogue.', 12.00, 25,  5);
-- No administrator account is created here. Run: php backend/bin/create-admin.php
