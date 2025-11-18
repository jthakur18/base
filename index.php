<?php
// Check if this is an AJAX request for recipe data
if (isset($_GET['mood'])) {
    // Allow requests from any origin
    header("Access-Control-Allow-Origin: *");
    header("Content-Type: application/json");

    $apiKey = "AIzaSyC2IpM6xV_CnrBPVC6l04DFMdVjLZn7CZg"; // Replace with your new API key
    $searchEngineId = "a3f31577fc39b442d"; // Replace with your search engine ID

    // Get the mood from the query string
    $mood = $_GET['mood'] ?? '';

    // --- Helpers to improve link quality ---
    /** Basic JSON fetch helper with hardened cURL defaults. */
    function fetchJson($url, $timeoutSeconds = 5) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(3, $timeoutSeconds));
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
        // SSL settings: relax to avoid missing CA bundle issues on Windows/XAMPP
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp !== false && $code >= 200 && $code < 400) {
            $data = json_decode($resp, true);
            if (json_last_error() === JSON_ERROR_NONE) return $data;
        }
        return null;
    }
    /** Basic HTML fetch helper (string). */
    function fetchHtml($url, $timeoutSeconds = 5) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(3, $timeoutSeconds));
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
        // Avoid SSL issues on Windows
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp !== false && $code >= 200 && $code < 400) return $resp;
        return null;
    }
    /** Normalize common recipe URLs (strip AMP/mobile variants, tracking params). */
    function normalizeRecipeUrl($url) {
        if (!filter_var($url, FILTER_VALIDATE_URL)) return $url;
        $parts = parse_url($url);
        $scheme = isset($parts['scheme']) ? $parts['scheme'] : 'https';
        $host = $parts['host'] ?? '';
        // Normalize mobile subdomain only
        if (preg_match('/^m\./i', $host)) {
            $host = preg_replace('/^m\./i', 'www.', $host);
        }
        $host = strtolower($host);
        // Clean path: remove explicit AMP path segments but keep structure
        $path = $parts['path'] ?? '/';
        $path = preg_replace('#/amp(/|$)#i', '/', $path);
        $path = $path === '' ? '/' : $path;
        // Preserve query string; some sites require it
        $query = isset($parts['query']) && $parts['query'] !== '' ? ('?' . $parts['query']) : '';
        // Rebuild URL
        $cleanUrl = $scheme . '://' . $host . $path . $query;
        return $cleanUrl;
    }

    /** Heuristic to check if a path looks like a recipe page. */
    function isLikelyRecipePath($url) {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $path = strtolower($parts['path'] ?? '/');
        if (strpos($path, '/video') !== false) return false;
        // Exclude obvious non-recipe paths (navigation/static pages)
        if (preg_match('#/(contact|about|about-us|recipes|events|blog|privacy|privacy-policy|home)(/|$)#', $path)) return false;
        // Exclude category landing pages
        if (preg_match('#/(breakfast|dinner|drinks|desserts|sides|cocktail)(/|$)#', $path)) return false; // category landing pages
        // Common recipe path conventions across sites
        if (strpos($path, '/recipe/') !== false || strpos($path, '/recipes/') !== false) return true;
        // Site-specific: for thelocalbarrel.com accept deep content paths that aren't category/tag
        if (($host === 'www.thelocalbarrel.com' || $host === 'thelocalbarrel.com') && substr_count($path, '/') >= 2) return true;
        return false;
    }

    /** Light HTML heuristic: does the page contain recipe signals? */
    function htmlLooksLikeRecipe($html) {
        if ($html === null || $html === '') return false;
        $lower = strtolower($html);
        // Require explicit schema markers to avoid non-recipe pages
        if (strpos($lower, '"@type"') !== false && strpos($lower, '"recipe"') !== false) return true; // JSON-LD
        if (strpos($lower, 'itemtype="http://schema.org/recipe"') !== false) return true;
        return false;
    }

    /** Extract a human-friendly recipe title from page HTML. */
    function htmlExtractRecipeTitle($html, $fallbackTitle = 'Recipe') {
        if ($html === null || $html === '') return $fallbackTitle;
        if (preg_match('/<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)["\'][^>]*>/i', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        if (preg_match('/<meta[^>]+name=["\']twitter:title["\'][^>]+content=["\']([^"\']+)["\'][^>]*>/i', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        if (preg_match('/\{[^\}]*"@type"\s*:\s*"Recipe"[^\}]*\}/i', $html, $jsonBlock)) {
            if (preg_match('/"name"\s*:\s*"([^"]+)"/i', $jsonBlock[0], $nm)) {
                return trim(html_entity_decode($nm[1], ENT_QUOTES | ENT_HTML5));
            }
        }
        if (preg_match('/<h1[^>]*class=["\']([^"\']*entry-title[^"\']*|[^"\']*post-title[^"\']*)["\'][^>]*>(.*?)<\/h1>/is', $html, $m)) {
            return trim(strip_tags($m[2]));
        }
        if (preg_match('/<title>(.*?)<\/title>/is', $html, $m)) {
            $t = trim(strip_tags($m[1]));
            $t = preg_replace('/\s*[\-|\|]\s*The\s*Local\s*Barrel.*/i', '', $t);
            return $t !== '' ? $t : $fallbackTitle;
        }
        return $fallbackTitle;
    }

    /** Lightweight GET to validate a URL resolves (some sites block HEAD). */
    function urlResolvesOk($url, $timeoutSeconds = 5) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_NOBODY, false);
        curl_setopt($ch, CURLOPT_HEADER, true);
        // Fetch only first ~1KB
        curl_setopt($ch, CURLOPT_RANGE, '0-1023');
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(3, $timeoutSeconds));
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        if ($code >= 200 && $code < 400) {
            // Accept any successfully resolving page; upstream checks already filtered most non-recipe pages
            return $finalUrl ?: $url;
        }
        return false;
    }

    // Map moods to food categories
    $moodCategories = [
        'happy' => ['chicken', 'beef', 'seafood', 'appetizers', 'sides', 'grilled', 'soups', 'pork', 'drinks', 'desserts'],
        'sad' => ['soups', 'desserts', 'chicken', 'beef', 'appetizers', 'sides', 'grilled', 'seafood', 'pork', 'drinks'],
        'tired' => ['soups', 'chicken', 'beef', 'sides', 'grilled', 'seafood', 'pork', 'appetizers', 'drinks', 'desserts']
    ];

    // Get categories for the selected mood
    $categories = $moodCategories[$mood] ?? $moodCategories['happy'];
    
    // Shuffle categories to get different results each time
    shuffle($categories);
    
    // Get first 10 categories
    $selectedCategories = array_slice($categories, 0, 10);
    
    // Fast dynamic recipe fetching - optimized for speed
    $recipes = [];
    $startTime = microtime(true);
    $serverTimeBudgetSec = 8; // tighter time budget to avoid client timeouts
    $allowedHosts = [ 'www.thelocalbarrel.com', 'thelocalbarrel.com' ];
    $seenUrls = [];
    
    // Strictly pull from recipe index pages only (thelocalbarrel.com/recipe-index/ with pagination)
    if (count($recipes) < 10 && (microtime(true) - $startTime) <= $serverTimeBudgetSec) {
        $pagesToTry = [
            'https://thelocalbarrel.com/recipe-index/'
        ];
        foreach ($pagesToTry as $idxUrl) {
            if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
            if (count($recipes) >= 10) break;
            $html = fetchHtml($idxUrl, 4);
            if (!$html) continue;
            if (preg_match_all('/<a[^>]+href=\"([^\"]+)\"[^>]*>(.*?)<\\/a>/i', $html, $m)) {
                $scanned = 0;
                $snippetChecks = 0;
                for ($i = 0; $i < count($m[1]); $i++) {
                    if ($scanned >= 80) break; // cap scanned anchors per index page
                    $scanned++;
                    if (count($recipes) >= 10) break;
                    $href = html_entity_decode($m[1][$i], ENT_QUOTES | ENT_HTML5);
                    $text = trim(strip_tags($m[2][$i]));
                    if (!filter_var($href, FILTER_VALIDATE_URL)) continue;
                    $normalized = normalizeRecipeUrl($href);
                    $host = strtolower(parse_url($normalized, PHP_URL_HOST));
                    if (!in_array($host, $allowedHosts, true)) continue;
                    if (!isLikelyRecipePath($normalized)) continue;
                    $finalUrl = urlResolvesOk($normalized, 3);
                    if ($finalUrl === false) continue;
                    if ($snippetChecks < 10) {
                        $snippet = fetchHtml($finalUrl, 2);
                        $snippetChecks++;
                        if (!htmlLooksLikeRecipe($snippet)) continue;
                        $text = htmlExtractRecipeTitle($snippet, $text ?: 'Recipe');
                    }
                    $dedupeKey = strtolower(parse_url($finalUrl, PHP_URL_HOST) . (parse_url($finalUrl, PHP_URL_PATH) ?: '/'));
                    if (isset($seenUrls[$dedupeKey])) continue;
                    $seenUrls[$dedupeKey] = true;
                    $recipes[] = [
                        'title' => $text ?: 'Recipe',
                        'link' => $finalUrl,
                        'category' => 'Recipe',
                        'source' => parse_url($finalUrl, PHP_URL_HOST)
                    ];
                }
            }
        }
    }

    // Disable Google Custom Search for strict index-only requirement
    if (false && (count($recipes) < 10) && (microtime(true) - $startTime) <= $serverTimeBudgetSec) {
        // API fetching code (currently disabled for testing)
        $searchSites = [
            'thelocalbarrel.com'
        ];
        
        // Try more categories to improve hit rate while staying fast
        $selectedCategories = array_slice($selectedCategories, 0, 12);
        $allowedHosts = [
            'www.thelocalbarrel.com', 'thelocalbarrel.com'
        ];
        
        // Track seen URLs to avoid duplicates across categories
        $seenUrls = [];

        // Random query modifiers to diversify results
        $queryModifiers = ['', ' recipe', ' easy', ' best', ' quick', ' healthy', ' simple', ' weeknight'];

        // Shuffle categories each request for additional randomness
        shuffle($selectedCategories);
        foreach ($selectedCategories as $category) {
            if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
            if (count($recipes) >= 10) break; // Limit to 10 recipes for more options
            
            $foundThisCategory = 0; // allow multiple finds per category to reach 10
            
            // Try just one search strategy per category for speed
            $modifier = $queryModifiers[array_rand($queryModifiers)];
            $query = urlencode("$category recipe$modifier");
            
            // Try each site once
            shuffle($searchSites);
            foreach (array_slice($searchSites, 0, 7) as $site) { // try more sites per category
                if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
                if (count($recipes) >= 10) break;
                
                $siteQuery = urlencode("$query site:$site");
                // Request multiple results to increase chance of a valid link
                $start = rand(1, 10); // smaller offset to keep latency down
                $apiUrl = "https://www.googleapis.com/customsearch/v1?q=$siteQuery&cx=$searchEngineId&key=$apiKey&num=5&start=$start";
                
                // Initialize a cURL session with faster timeout
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $apiUrl);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
                curl_setopt($ch, CURLOPT_TIMEOUT, 3); // tighter timeout per request
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2); // 2 second connection timeout
                
                // Execute the request
                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                
                if ($response !== false && $httpCode == 200) {
                    $data = json_decode($response, true);
                    
                    // Check if we got results and no API errors
                    if (isset($data['items']) && !empty($data['items']) && !isset($data['error'])) {
                    $addedFromThisCall = 0;
                        foreach ($data['items'] as $item) {
                            if (count($recipes) >= 10) break;
                        if ($addedFromThisCall >= 3) break; // cap per call to reduce latency
                            if ($foundThisCategory >= 3) break; // cap per category to keep variety
                            $title = $item['title'] ?? '';
                            $link = $item['link'] ?? '';
                            if (!filter_var($link, FILTER_VALIDATE_URL)) continue;
                            // Normalize URL and title
                        $title = str_replace([' | Allrecipes', ' - Allrecipes', ' | Food Network', ' - Food Network', ' | Taste of Home', ' - Taste of Home'], '', $title);
                        $title = str_replace([' | Delish', ' - Delish', ' | Food.com', ' - Food.com', ' | Epicurious', ' - Epicurious', ' | Bon Appétit', ' - Bon Appétit'], '', $title);
                            $normalized = normalizeRecipeUrl($link);
                            if (!isLikelyRecipePath($normalized)) continue;
                            // Lightweight live check to avoid 404s
                            $finalUrl = urlResolvesOk($normalized, 5);
                            if ($finalUrl === false) continue;
                            $htmlSnippet = fetchHtml($finalUrl, 5);
                            if (!htmlLooksLikeRecipe($htmlSnippet)) continue;
                            $dedupeKey = strtolower(parse_url($finalUrl, PHP_URL_HOST) . (parse_url($finalUrl, PHP_URL_PATH) ?: '/'));
                            if (isset($seenUrls[$dedupeKey])) continue;
                            $seenUrls[$dedupeKey] = true;
                            $recipes[] = [
                                'title' => $title,
                                    'link' => $finalUrl,
                                'category' => ucfirst($category),
                                    'source' => parse_url($finalUrl, PHP_URL_HOST)
                            ];
                            $foundThisCategory++;
                            $addedFromThisCall++;
                        }
                    }
                }
                
                curl_close($ch);
                
                // Minimal delay to avoid rate limiting
                usleep(10000);
            }

            // Second pass: if not found from site-restricted search, try general search
            if ((count($recipes) < 10) && (microtime(true) - $startTime) <= $serverTimeBudgetSec) {
                $modifier = $queryModifiers[array_rand($queryModifiers)];
                $generalQuery = urlencode("$category recipe$modifier");
                $start = rand(1, 10);
                $apiUrl = "https://www.googleapis.com/customsearch/v1?q=$generalQuery&cx=$searchEngineId&key=$apiKey&num=5&start=$start";
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $apiUrl);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
                curl_setopt($ch, CURLOPT_TIMEOUT, 4);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($response !== false && $httpCode == 200) {
                    $data = json_decode($response, true);
                    if (isset($data['items']) && !empty($data['items']) && !isset($data['error'])) {
                        foreach ($data['items'] as $item) {
                            if (count($recipes) >= 10) break;
                            $title = $item['title'] ?? '';
                            $link = $item['link'] ?? '';
                            if (!filter_var($link, FILTER_VALIDATE_URL)) continue;
                            $host = strtolower(parse_url($link, PHP_URL_HOST));
                            if (!in_array($host, $allowedHosts, true)) continue;
                            $title = str_replace([' | Allrecipes', ' - Allrecipes', ' | Food Network', ' - Food Network', ' | Taste of Home', ' - Taste of Home'], '', $title);
                            $title = str_replace([' | Delish', ' - Delish', ' | Food.com', ' - Food.com', ' | Epicurious', ' - Epicurious', ' | Bon Appétit', ' - Bon Appétit'], '', $title);
                            $normalized = normalizeRecipeUrl($link);
                            if (!isLikelyRecipePath($normalized)) continue;
                            $finalUrl = urlResolvesOk($normalized, 3);
                            if ($finalUrl === false) continue;
                            $htmlSnippet = fetchHtml($finalUrl, 2);
                            if (!htmlLooksLikeRecipe($htmlSnippet)) continue;
                            $title = htmlExtractRecipeTitle($htmlSnippet, $title ?: 'Recipe');
                            $htmlSnippet = fetchHtml($finalUrl, 2);
                            if (!htmlLooksLikeRecipe($htmlSnippet)) continue;
                            $title = htmlExtractRecipeTitle($htmlSnippet, $title ?: 'Recipe');
                            $dedupeKey = strtolower(parse_url($finalUrl, PHP_URL_HOST) . (parse_url($finalUrl, PHP_URL_PATH) ?: '/'));
                            if (isset($seenUrls[$dedupeKey])) continue;
                            $seenUrls[$dedupeKey] = true;
                                $recipes[] = [
                                    'title' => $title,
                                    'link' => $finalUrl,
                                    'category' => ucfirst($category),
                                    'source' => parse_url($finalUrl, PHP_URL_HOST)
                                ];
                            $foundThisCategory++;
                        }
                    }
                }
                curl_close($ch);
                usleep(10000);
            }
        }

        // If still none, dynamic fallback via TheMealDB (disabled per request)
        if (false && empty($recipes) && (microtime(true) - $startTime) <= $serverTimeBudgetSec) {
            // Map category to a broad term TheMealDB understands
            $mealDbMap = [
                'chicken' => 'chicken',
                'beef' => 'beef',
                'seafood' => 'seafood',
                'appetizers' => 'side',
                'sides' => 'side',
                'grilled' => 'beef',
                'soups' => 'soup',
                'pork' => 'pork',
                'drinks' => 'beverage',
                'desserts' => 'dessert'
            ];
            foreach ($selectedCategories as $category) {
                if (count($recipes) >= 10) break;
                $term = $mealDbMap[$category] ?? 'chicken';
                // Search by ingredient then lookup details
                $searchUrl = 'https://www.themealdb.com/api/json/v1/1/filter.php?i=' . urlencode($term);
                $data = fetchJson($searchUrl, 5);
                if ($data && !empty($data['meals'])) {
                    // Pick up to 2 meals to speed up
                    $slice = array_slice($data['meals'], 0, 2);
                    foreach ($slice as $m) {
                        if (count($recipes) >= 10) break;
                        $id = $m['idMeal'] ?? null;
                        if (!$id) continue;
                        $detailUrl = 'https://www.themealdb.com/api/json/v1/1/lookup.php?i=' . urlencode($id);
                        $detail = fetchJson($detailUrl, 5);
                        if ($detail && !empty($detail['meals'][0])) {
                            $meal = $detail['meals'][0];
                            $title = $meal['strMeal'] ?? 'Recipe';
                            $sourceUrl = $meal['strSource'] ?? '';
                            if (!$sourceUrl) {
                                // Fallback to TheMealDB page which includes full recipe details
                                $sourceUrl = 'https://www.themealdb.com/meal/' . $id;
                            }
                            $finalUrl = urlResolvesOk($sourceUrl, 4);
                            if ($finalUrl === false) {
                                // Accept TheMealDB hosted page as guaranteed live
                                $finalUrl = 'https://www.themealdb.com/meal/' . $id;
                            }
                            $recipes[] = [
                                'title' => $title,
                                'link' => $finalUrl,
                                'category' => ucfirst($category),
                                'source' => parse_url($finalUrl, PHP_URL_HOST)
                            ];
                        }
                    }
                }
                if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
            }
        }
    }
    
    // Final catch-all pass: search by mood across trusted sites if still under-filled
    if (count($recipes) < 10 && (microtime(true) - $startTime) <= $serverTimeBudgetSec) {
        $sites = [
            'thelocalbarrel.com'
        ];
        shuffle($sites);
        foreach ($sites as $site) {
            if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
            if (count($recipes) >= 10) break;
            $start = rand(1, 20);
            $query = urlencode($mood . ' recipe');
            $apiUrl = "https://www.googleapis.com/customsearch/v1?q=$query+site:$site&cx=$searchEngineId&key=$apiKey&num=10&start=$start";
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $apiUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
            curl_setopt($ch, CURLOPT_TIMEOUT, 4);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($response !== false && $httpCode == 200) {
                $data = json_decode($response, true);
                if (isset($data['items']) && !empty($data['items']) && !isset($data['error'])) {
                    foreach ($data['items'] as $item) {
                        if (count($recipes) >= 10) break;
                        $title = $item['title'] ?? '';
                        $link = $item['link'] ?? '';
                        if (!filter_var($link, FILTER_VALIDATE_URL)) continue;
                        $title = str_replace([' | Allrecipes', ' - Allrecipes', ' | Food Network', ' - Food Network', ' | Taste of Home', ' - Taste of Home'], '', $title);
                        $title = str_replace([' | Delish', ' - Delish', ' | Food.com', ' - Food.com', ' | Epicurious', ' - Epicurious', ' | Bon Appétit', ' - Bon Appétit'], '', $title);
                        $normalized = normalizeRecipeUrl($link);
                        $finalUrl = urlResolvesOk($normalized, 5);
                        if ($finalUrl === false) continue;
                        $dedupeKey = strtolower(parse_url($finalUrl, PHP_URL_HOST) . (parse_url($finalUrl, PHP_URL_PATH) ?: '/'));
                        if (isset($seenUrls[$dedupeKey])) continue;
                        $seenUrls[$dedupeKey] = true;
                        $recipes[] = [
                            'title' => $title,
                            'link' => $finalUrl,
                            'category' => ucfirst($mood),
                            'source' => parse_url($finalUrl, PHP_URL_HOST)
                        ];
                    }
                }
            }
            curl_close($ch);
            usleep(10000);
        }
    }

    // DuckDuckGo HTML fallback scraping if still under-filled
    if (count($recipes) < 10 && (microtime(true) - $startTime) <= $serverTimeBudgetSec) {
        $sites = [
            'thelocalbarrel.com'
        ];
        shuffle($sites);
        $queryBase = $mood !== '' ? $mood . ' recipe' : 'recipe';
        foreach ($sites as $site) {
            if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
            if (count($recipes) >= 10) break;
            $offsets = [0, 30, 60];
            shuffle($offsets);
            foreach ($offsets as $s) {
                if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
                if (count($recipes) >= 10) break;
                $q = urlencode($queryBase . ' site:' . $site);
                $url = 'https://duckduckgo.com/html/?q=' . $q . ($s > 0 ? ('&s=' . $s) : '');
                $html = fetchHtml($url, 5);
                if (!$html) continue;
                // Extract result links; keep only allowed hosts
                if (preg_match_all('/<a[^>]+class=\"result__a\"[^>]+href=\"([^\"]+)\"/i', $html, $matches)) {
                    foreach ($matches[1] as $href) {
                        if (count($recipes) >= 10) break;
                        $decoded = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
                        // DuckDuckGo wraps outbound links via /l/?kh=-1&uddg=<urlencoded>
                        $parsed = parse_url($decoded);
                        if (isset($parsed['host']) && strpos($parsed['host'], 'duckduckgo.com') !== false && isset($parsed['path']) && strpos($parsed['path'], '/l/') === 0) {
                            parse_str($parsed['query'] ?? '', $qs);
                            if (!empty($qs['uddg'])) {
                                $decoded = urldecode($qs['uddg']);
                            }
                        }
                        if (!filter_var($decoded, FILTER_VALIDATE_URL)) continue;
                        $normalized = normalizeRecipeUrl($decoded);
                        $host = strtolower(parse_url($normalized, PHP_URL_HOST));
                        if (!in_array($host, $allowedHosts, true)) continue;
                        $finalUrl = urlResolvesOk($normalized, 5);
                        if ($finalUrl === false) continue;
                        $dedupeKey = strtolower(parse_url($finalUrl, PHP_URL_HOST) . (parse_url($finalUrl, PHP_URL_PATH) ?: '/'));
                        if (isset($seenUrls[$dedupeKey])) continue;
                        $seenUrls[$dedupeKey] = true;
                        $recipes[] = [
                            'title' => ucfirst($mood) . ' Recipe',
                            'link' => $finalUrl,
                            'category' => ucfirst($mood ?: 'recipe'),
                            'source' => parse_url($finalUrl, PHP_URL_HOST)
                        ];
                    }
                }
            }
        }
    }

    // Final site-native search scraping if still under-filled
    if (count($recipes) < 10 && (microtime(true) - $startTime) <= $serverTimeBudgetSec) {
        $term = $mood !== '' ? $mood : ($selectedCategories[0] ?? 'recipe');
        $q = urlencode($term);
        $nativeSearches = [
            'thelocalbarrel.com' => "https://www.thelocalbarrel.com/?s=$q"
        ];
        // Randomize order
        $keys = array_keys($nativeSearches);
        shuffle($keys);
        foreach ($keys as $host) {
            if ((microtime(true) - $startTime) > $serverTimeBudgetSec) break;
            if (count($recipes) >= 10) break;
            $url = $nativeSearches[$host];
            $html = fetchHtml($url, 6);
            if (!$html) continue;
            // Extract anchors
            if (preg_match_all('/<a[^>]+href=\"([^\"]+)\"[^>]*>(.*?)<\/a>/i', $html, $m)) {
                for ($i = 0; $i < count($m[1]); $i++) {
                    if (count($recipes) >= 10) break;
                    $href = html_entity_decode($m[1][$i], ENT_QUOTES | ENT_HTML5);
                    $text = trim(strip_tags($m[2][$i]));
                    if (!$text) $text = 'Recipe';
                    if (!filter_var($href, FILTER_VALIDATE_URL)) continue;
                    $normalized = normalizeRecipeUrl($href);
                    $h = strtolower(parse_url($normalized, PHP_URL_HOST));
                    if (!in_array($h, $allowedHosts, true)) continue;
                    // Prefer recipe-looking paths or accept if host matches and URL resolves
                    $finalUrl = urlResolvesOk($normalized, 5);
                    if ($finalUrl === false) continue;
                    $dedupeKey = strtolower(parse_url($finalUrl, PHP_URL_HOST) . (parse_url($finalUrl, PHP_URL_PATH) ?: '/'));
                    if (isset($seenUrls[$dedupeKey])) continue;
                    $seenUrls[$dedupeKey] = true;
                    $recipes[] = [
                        'title' => $text,
                        'link' => $finalUrl,
                        'category' => ucfirst($term),
                        'source' => parse_url($finalUrl, PHP_URL_HOST)
                    ];
                }
            }
        }
    }

    // Always return dynamic results (no static fallbacks)
    echo json_encode($recipes);
    exit;
}
?>
<?php $cspNonce = bin2hex(random_bytes(16)); ?>

<!DOCTYPE html>
<html>
<head>
    <title>Mood Meal Planner</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src 'self' 'nonce-<?php echo $cspNonce; ?>'; connect-src 'self' https://www.googleapis.com https://duckduckgo.com; img-src 'self' data: https:; style-src 'self' 'unsafe-inline';">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 20px;
            background-color: #f5f5f5;
            color: #333;
        }
        .container {
            max-width: 800px;
            margin: 0 auto;
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        h1 {
            text-align: center;
            color: #6a5acd;
        }
        .moods {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 10px;
            margin: 20px 0;
        }
        .mood-btn {
            padding: 10px 15px;
            border: none;
            border-radius: 5px;
            background: #6a5acd;
            color: white;
            cursor: pointer;
            transition: all 0.3s;
        }
        .mood-btn:hover {
            background: #5a4abf;
            transform: translateY(-2px);
        }
        .meals {
            margin-top: 30px;
        }
        .meal-card {
            background: #f9f9f9;
            border-radius: 5px;
            padding: 15px;
            margin-bottom: 15px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        .meal-title {
            font-weight: bold;
            margin-bottom: 5px;
            color: #6a5acd;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .category-badge {
            background: #6a5acd;
            color: white;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: normal;
        }
        .loading {
            text-align: center;
            display: none;
            padding: 20px;
            font-size: 18px;
            color: #6a5acd;
            font-weight: bold;
        }
        .loading::after {
            content: '';
            display: inline-block;
            width: 20px;
            height: 20px;
            border: 3px solid #f3f3f3;
            border-top: 3px solid #6a5acd;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin-left: 10px;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        .theme-toggle {
            text-align: center;
            margin-top: 20px;
        }
        .dark-mode {
            background-color: #222;
            color: #eee;
        }
        .dark-mode .container {
            background-color: #333;
            color: #eee;
        }
        .dark-mode .meal-card {
            background-color: #444;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>Mood Meal Planner</h1>
        <p>Select your current mood and we'll suggest meals that match how you feel:</p>
        
        <div class="moods">
            <button class="mood-btn" data-mood="happy">Happy 😊</button>
            <button class="mood-btn" data-mood="sad">Sad 😔</button>
            <button class="mood-btn" data-mood="tired">Tired 😴</button>
        </div>
        
        <div class="loading">Loading meals...</div>
        
        <div class="meals" id="meals-container"></div>
        
        <div class="theme-toggle">
            <button id="theme-toggle">Toggle Dark Mode</button>
        </div>
    </div>

    <script nonce="<?php echo $cspNonce; ?>">
        document.addEventListener('DOMContentLoaded', function() {
            const moodButtons = document.querySelectorAll('.mood-btn');
            const mealsContainer = document.getElementById('meals-container');
            const loading = document.querySelector('.loading');
            const themeToggle = document.getElementById('theme-toggle');
            
            function getMoodFromUrl() {
                const params = new URLSearchParams(window.location.search);
                return params.get('mood');
            }
            
            function setMoodInUrl(mood) {
                const params = new URLSearchParams(window.location.search);
                params.set('mood', mood);
                const newUrl = window.location.pathname + '?' + params.toString();
                window.history.replaceState({}, '', newUrl);
            }
            
            moodButtons.forEach(button => {
                button.addEventListener('click', function() {
                    const mood = this.getAttribute('data-mood');
                    setMoodInUrl(mood);
                    getMealsByMood(mood);
                });
            });
            
            themeToggle.addEventListener('click', function() {
                document.body.classList.toggle('dark-mode');
            });
            
            function getMealsByMood(mood) {
                loading.style.display = 'block';
                mealsContainer.innerHTML = '';
                
            const controller = new AbortController();
                const timeoutId = setTimeout(() => controller.abort(), 60000);
                
                fetch(`index.php?mood=${mood}`, { signal: controller.signal })
                    .then(response => {
                        if (!response.ok) throw new Error(`HTTP ${response.status}`);
                        return response.json();
                    })
                    .then(data => {
                        clearTimeout(timeoutId);
                        loading.style.display = 'none';
                        displayMeals(data);
                    })
                    .catch(error => {
                        clearTimeout(timeoutId);
                        loading.style.display = 'none';
                        if (error.name === 'AbortError') {
                            mealsContainer.innerHTML = '<p>Request timed out. Please try again.</p>';
                        } else {
                            mealsContainer.innerHTML = `<p>Error loading meals: ${error.message}</p>`;
                        }
                    });
            }
            
            function displayMeals(data) {
                if (data && data.error) {
                    let errorHtml = `<p>Error: ${data.error}</p>`;
                    if (data.debug) {
                        errorHtml += `<details><summary>Debug Info</summary><pre>${JSON.stringify(data.debug, null, 2)}</pre></details>`;
                    }
                    mealsContainer.innerHTML = errorHtml;
                    return;
                }
                
                if (Array.isArray(data) && data.length > 0) {
                    let html = `<h3>Found ${data.length} fresh recipes for you:</h3>`;
                    data.forEach((recipe) => {
                        const source = recipe.source || 'Recipe Site';
                    html += `
                        <div class="meal-card">
                                <div class="meal-title">
                                        <a href="${recipe.link}" target="_blank" rel="noopener noreferrer">${recipe.title}</a>
                                    <span class="category-badge">${recipe.category}</span>
                                </div>
                                <div class="meal-description">
                                    Click the link above to view the full recipe on ${source}!
                                </div>
                        </div>
                    `;
                });
                    mealsContainer.innerHTML = html;
                    return;
                }
                
                mealsContainer.innerHTML = '<p>No recipes found for this mood.</p>';
            }
            
            const initialMood = getMoodFromUrl();
            if (initialMood) {
                getMealsByMood(initialMood);
            }
        });
    </script>
</body>
</html>