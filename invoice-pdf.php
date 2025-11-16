<?php
// Generate and stream invoice PDF on-demand to ensure the correct invoice is shown
// Usage: invoice-pdf.php?id=INVOICE_NUMBER

include_once('includes/config.php');
include_once('invoice.php');

// Helper function to check if path is absolute
function is_absolute_path($path) {
    return (strlen($path) > 0 && ($path[0] === '/' || (strlen($path) > 1 && $path[1] === ':')));
}

// Validate input
$id = isset($_GET['id']) ? trim($_GET['id']) : '';
if(empty($id)) {
    header('Content-Type: text/plain');
    echo 'Invoice ID is required.';
    exit;
}

// Ensure database connection exists ($mysqli is created in includes/config.php)
if(!isset($mysqli) || $mysqli->connect_error) {
    header('Content-Type: text/plain');
    echo 'Database connection not available.';
    exit;
}

// Fetch invoice
$stmt = $mysqli->prepare("SELECT * FROM invoices WHERE invoice = ? LIMIT 1");
$stmt->bind_param('s', $id);
$stmt->execute();
$res = $stmt->get_result();
$invoice_row = $res->fetch_assoc();
$stmt->close();

if(!$invoice_row) {
    header('Content-Type: text/plain');
    echo 'Invoice not found.';
    exit;
}

// Fetch customer
$stmt = $mysqli->prepare("SELECT * FROM customers WHERE invoice = ? LIMIT 1");
$stmt->bind_param('s', $id);
$stmt->execute();
$res = $stmt->get_result();
$customer = $res->fetch_assoc();
$stmt->close();

// Fetch items
$stmt = $mysqli->prepare("SELECT * FROM invoice_items WHERE invoice = ?");
$stmt->bind_param('s', $id);
$stmt->execute();
$res = $stmt->get_result();
$items = array();
while($row = $res->fetch_assoc()) {
    $items[] = $row;
}
$stmt->close();

// Create and populate invoice
date_default_timezone_set(TIMEZONE);
$invoice = new invoicr("A4", CURRENCY, "en");
$invoice->setNumberFormat('.',',');

// Convert relative logo path to absolute path
$logo_path = COMPANY_LOGO;
if(!file_exists($logo_path) && !is_absolute_path($logo_path)) {
    $logo_path = __DIR__ . DIRECTORY_SEPARATOR . $logo_path;
}
$invoice->setLogo($logo_path, COMPANY_LOGO_WIDTH, COMPANY_LOGO_HEIGHT);
$invoice->setColor(INVOICE_THEME);
$invoice->setType($invoice_row['invoice_type']);
$invoice->setReference($invoice_row['invoice']);
$invoice->setDate($invoice_row['invoice_date']);
$invoice->setDue($invoice_row['invoice_due_date']);
$invoice->setFrom(array(COMPANY_NAME,COMPANY_ADDRESS_1,COMPANY_ADDRESS_2,COMPANY_COUNTY,COMPANY_POSTCODE,COMPANY_NUMBER,COMPANY_VAT));

$to_array = array();
if($customer) {
    $to_array = array($customer['name'],$customer['address_1'],$customer['address_2'],$customer['town'],$customer['county'],$customer['postcode'],"Phone: ".$customer['phone']);
} else {
    $to_array = array();
}
$invoice->setTo($to_array);

$ship_array = array();
if($customer) {
    $ship_array = array($customer['name_ship'],$customer['address_1_ship'],$customer['address_2_ship'],$customer['town_ship'],$customer['county_ship'],$customer['postcode_ship'],'');
}
$invoice->shipTo($ship_array);

// Add items
foreach($items as $it) {
    $item_product = $it['product'];
    $item_qty = $it['qty'];
    $item_price = $it['price'];
    $item_discount = $it['discount'];
    $item_subtotal = $it['subtotal'];
    if(defined('ENABLE_VAT') && ENABLE_VAT == true) {
        $item_vat = (VAT_RATE / 100) * $item_subtotal;
    } else {
        $item_vat = 0;
    }
    $invoice->addItem($item_product,'',$item_qty,$item_vat,$item_price,$item_subtotal,$item_discount);
}

// Add totals following same order as other scripts
$invoice->addTotal("Total", $invoice_row['subtotal']);
if(!empty($invoice_row['discount'])) {
    $invoice->addTotal("Discount", $invoice_row['discount']);
}
if(!empty($invoice_row['shipping'])) {
    $invoice->addTotal("Delivery", $invoice_row['shipping']);
}
if(defined('ENABLE_VAT') && ENABLE_VAT == true) {
    $invoice->addTotal("TAX/VAT ".VAT_RATE."%", $invoice_row['vat']);
}
$invoice->addTotal("Total Due", $invoice_row['total'], true);

$invoice->addBadge($invoice_row['status']);

if(!empty($invoice_row['notes'])) {
    $invoice->addTitle("Customer Notes");
    $invoice->addParagraph($invoice_row['notes']);
}

$invoice->addTitle("Payment information");
$invoice->addParagraph(PAYMENT_DETAILS);
$invoice->setFooternote(FOOTER_NOTE);

// Save to file (so other parts of the app that expect files still work) and stream to browser
$outPath = 'invoices/'. $id .'.pdf';
$invoice->render($outPath, 'F');

if(file_exists($outPath)) {
    // prevent caching and stream
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="'.$id.'.pdf"');
    header('Content-Transfer-Encoding: binary');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    readfile($outPath);
    exit;
} else {
    header('Content-Type: text/plain');
    echo 'Unable to generate PDF.';
    exit;
}

?>
