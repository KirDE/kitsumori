<?php

namespace kirde\KobametalBot;

class Hanabie
{
    private const SHOP_ORIGIN = 'https://www.sonymusicshop.jp';
    private const LEGACY_DATA_FILE = __DIR__ . '/dumps/hanabie_products.json';
    private readonly string $groupCode;
    private readonly string $stateKey;
    private array $products = [];
    private ?array $previousProducts;
    private array $newProducts = [];

    public function __construct(private readonly Bot $bot)
    {
        $shop = $bot->themeProfile()['shop'] ?? [];
        $this->groupCode = $shop['group_code'] ?? '';
        if (!preg_match('/^[A-Z0-9]{1,32}$/D', $this->groupCode)) {
            throw new \InvalidArgumentException('Configured shop alert needs profile shop.group_code');
        }
        $this->stateKey = 'hanabie_products_' . $this->groupCode;
        $stored = $bot->getState($this->stateKey);
        // Keep the unscoped legacy snapshot intact. Import it only for the
        // profile explicitly assigned to that original shop.
        if (!$stored && !empty($shop['import_legacy']) && is_file(self::LEGACY_DATA_FILE)) {
            $stored = file_get_contents(self::LEGACY_DATA_FILE);
        }
        $this->previousProducts = $stored ? json_decode($stored, true, 512, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * Fetch products from the Sony Music Shop website
     * 
     * @return array Array of products
     */
    public function fetchProducts()
    {
        $html = $this->fetchWebpage(self::SHOP_ORIGIN . '/m/sear/groupShw.php?cd=' . $this->groupCode);
        if (!$html || !($this->products = $this->extractProducts($html))) {
            throw new \RuntimeException('Shop page unavailable or no products identified');
        }
        $this->bot->setState($this->stateKey, json_encode($this->products, JSON_THROW_ON_ERROR));
        return $this->products;
    }

    /**
     * Fetch webpage content
     * 
     * @param string $url URL to fetch
     * @return string|false Webpage content or false on failure
     */
    protected function fetchWebpage(string $url): string|false
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_FAILONERROR, true);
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
            $product['artist'] = '';
        }

        // Extract product type
        if (preg_match('/<p class="type"><span>(.*?)<\/span><\/p>/s', $itemHtml, $typeMatch)) {
            $product['type'] = trim(strip_tags($typeMatch[1]));
        } else {
            $product['type'] = '';
        }

        // Extract product image
        if (preg_match('/background-image:url\(\'(.*?)\'\)/s', $itemHtml, $imgMatch)) {
            $product['image'] = self::SHOP_ORIGIN . $imgMatch[1];
        } else {
            $product['image'] = '';
        }

        // Add timestamp
        $product['timestamp'] = time();

        return $product;
    }

    /**
     * Check for new products
     * 
     * @return array Array of new products
     */
    public function checkForNewProducts()
    {
        $this->fetchProducts();
        // Older versions saved [] on maintenance pages. Prime those snapshots silently too.
        $this->newProducts = !$this->previousProducts
            ? [] : array_diff_key($this->products, $this->previousProducts);
        $this->previousProducts = $this->products;
        return $this->newProducts;
    }

    /**
     * Get notification message for new products
     * 
     * @return array
     */
    public function getNotificationMessage()
    {
        $messages = [];

        foreach ($this->newProducts as $product) {
            $message = "🎵 New product! 🎵\n\n";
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
                $message .= "🖼️ <a href=\"" . htmlspecialchars($highQualityImage) . "\">View Image</a>\n";
            }
            $message .= "🔗 <a href=\"" . htmlspecialchars($product['url']) . "\">View Product</a>\n";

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
        $log = Helpers\RuntimeConfig::logRecord(' '.$text, $this->bot->botName);
        file_put_contents($filename, $log, FILE_APPEND | LOCK_EX);
    }
}
