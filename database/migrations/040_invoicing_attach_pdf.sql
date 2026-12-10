-- Invoices are e-mailed as a link (views/downloads are logged as delivery proof). Customers whose
-- accounting systems need the file can get the PDF attached as well.
ALTER TABLE bookkeeping_customers ADD COLUMN attach_pdf TINYINT(1) NOT NULL DEFAULT 0 AFTER language;
