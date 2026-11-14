<?php

namespace kirde\KobametalBot;

class Hanabie
{
    const SONY_MUSIC_SHOP_URL = 'https://www.sonymusicshop.jp/m/sear/groupShw.php?cd=G001377';
    const DATA_FILE = 'dumps/hanabie_products.json';
    private $products = [];
    private $previousProducts = [];
    private $newProducts = [];

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->ensureDataDirectoryExists();
        $this->loadPreviousProducts();
    }

    /**
     * Ensure the data directory exists
     */
    private function ensureDataDirectoryExists()
    {
        if (!file_exists(dirname(self::DATA_FILE))) {
            mkdir(dirname(self::DATA_FILE), 0777, true);
        }
    }

    /**
     * Load previous products from the data file
     */
    private function loadPreviousProducts()
    {
        if (file_exists(self::DATA_FILE)) {
            $data = file_get_contents(self::DATA_FILE);
            $this->previousProducts = json_decode($data, true) ?: [];
        }
    }

    /**
     * Fetch products from the Sony Music Shop website
     * 
     * @return array Array of products
     */
    public function fetchProducts()
    {
        $html = $this->fetchWebpage(self::SONY_MUSIC_SHOP_URL);
        if (!$html) {
            $this->log('Failed to fetch webpage');
            return [];
        }

        $this->products = $this->extractProducts($html);
        $this->saveProducts();

        return $this->products;
    }

    /**
     * Fetch webpage content
     * 
     * @param string $url URL to fetch
     * @return string|false Webpage content or false on failure
     */
    private function fetchWebpage($url)
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36');
        $result = curl_exec($ch);
        curl_close($ch);

        return $result;
    }

    /**
     * Extract products from HTML
     * 
     * @param string $html HTML content
     * @return array Array of products
     */
    private function extractProducts($html)
    {
        $products = [];

        // Log a sample of the HTML for debugging
        $this->log("HTML sample (first 500 chars): " . substr($html, 0, 500));

        // Extract product items using regular expressions
        $pattern = '/<li class="custom__spec">(.*?)<\/li>/s';
        if (preg_match_all($pattern, $html, $matches)) {
            $this->log("Found " . count($matches[1]) . " products with pattern: " . $pattern);
            foreach ($matches[1] as $item) {
                $product = $this->extractProductInfo($item);
                if ($product) {
                    $products[$product['id']] = $product;
                }
            }
        }

        $this->log("Extracted " . count($products) . " products");
        return $products;
    }

    /**
     * Extract product information from an item HTML
     * 
     * @param string $itemHtml Item HTML
     * @return array|null Product information or null if extraction failed
     */
    private function extractProductInfo($itemHtml)
    {
        $product = [];

        // Extract product ID
        if (preg_match('/href=".*?cd=([A-Z0-9]+).*?"/s', $itemHtml, $idMatch)) {
            $product['id'] = $idMatch[1];
        } else {
            return null; // Skip if no ID found
        }

        // Extract product URL
        if (preg_match('/href="(.*?)"/s', $itemHtml, $urlMatch)) {
            $product['url'] = $urlMatch[1];
        } else {
            $product['url'] = '';
        }

        // Extract product name
        if (preg_match('/<a class="title text__link"[^>]*>(.*?)<\/a>/s', $itemHtml, $nameMatch)) {
            $product['name'] = trim(strip_tags($nameMatch[1]));
        } else {
            $product['name'] = 'Unknown Product';
        }

        // Extract product price
        if (preg_match('/<p class="text__red">(.*?)<\/p>/s', $itemHtml, $priceMatch)) {
            $product['price'] = trim(strip_tags($priceMatch[1]));
        } else {
            $product['price'] = '';
        }

        // Extract artist name
        if (preg_match('/<a class="artist text__link"[^>]*>(.*?)<\/a>/s', $itemHtml, $artistMatch)) {
            $product['artist'] = trim(strip_tags($artistMatch[1]));
        } else {
            $product['artist'] = 'HANABIE';
        }

        // Extract product type
        if (preg_match('/<p class="type"><span>(.*?)<\/span><\/p>/s', $itemHtml, $typeMatch)) {
            $product['type'] = trim(strip_tags($typeMatch[1]));
        } else {
            $product['type'] = '';
        }

        // Extract product image
        if (preg_match('/background-image:url\(\'(.*?)\'\)/s', $itemHtml, $imgMatch)) {
            $product['image'] = 'https://www.sonymusicshop.jp' . $imgMatch[1];
        } else {
            $product['image'] = '';
        }

        // Add timestamp
        $product['timestamp'] = time();

        return $product;
    }

    /**
     * Save products to the data file
     */
    private function saveProducts()
    {
        file_put_contents(self::DATA_FILE, json_encode($this->products, JSON_PRETTY_PRINT));
    }

    /**
     * Check for new products
     * 
     * @return array Array of new products
     */
    public function checkForNewProducts()
    {
        $this->fetchProducts();
        $this->newProducts = [];

        foreach ($this->products as $id => $product) {
            if (!isset($this->previousProducts[$id])) {
                $this->newProducts[$id] = $product;
            }
        }

        return $this->newProducts;
    }

    /**
     * Get notification message for new products
     * 
     * @return array|string Array of notification messages or a single message if no products found
     */
    public function getNotificationMessage()
    {
        if (empty($this->newProducts)) {
            return "No new HANABIE products found.";
        }

        $messages = [];

        foreach ($this->newProducts as $product) {
            $message = "🎵 New HANABIE product found! 🎵\n\n";
            $message .= "🔹 <b>" . htmlspecialchars($product['name']) . "</b>\n";

            if (!empty($product['artist'])) {
                $message .= "👩‍🎤 " . htmlspecialchars($product['artist']) . "\n";
            }

            if (!empty($product['type'])) {
                $message .= "📦 " . htmlspecialchars($product['type']) . "\n";
            }

            if (!empty($product['price'])) {
                $message .= "💰 " . htmlspecialchars($product['price']) . "\n";
            }
            // Add image link with improved quality
            if (!empty($product['image'])) {
                // Replace 196_320 with 441_720 for better quality
                $highQualityImage = str_replace('196_320', '441_720', $product['image']);
                $message .= "🖼️ <a href=\"" . $highQualityImage . "\">View Image</a>\n";
            }
            $message .= "🔗 <a href=\"" . $product['url'] . "\">View Product</a>\n";

            $messages[] = $message;
        }

        return $messages;
    }

    /**
     * Log message
     * 
     * @param mixed $text Text to log
     */
    public function log($text)
    {
        $filename = Helpers\RuntimeConfig::path('logs',__DIR__.'/logs').'/hanabie_log_' . date("Y-m") . ".txt";
        $text = is_array($text) ? print_r($text, true) : $text;
        $log = date("Y-m-d H:i:s") . "; " . $text . "\n";
        file_put_contents($filename, $log, FILE_APPEND);
    }
}
