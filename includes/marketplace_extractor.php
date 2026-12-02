<?php
/**
 * Permitted Marketplace URL & AI-Assisted Research Extractor.
 *
 * Strictly obeys access controls: never bypasses logins, CAPTCHAs, or anti-bot gates,
 * and never invents unavailable prices, suppliers, or specifications.
 */

function marketplace_detect_from_url(string $url): string
{
    $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
    if (str_contains($host, '1688.com')) return '1688';
    if (str_contains($host, 'taobao.com')) return 'Taobao';
    if (str_contains($host, 'tmall.com')) return 'Tmall';
    if (str_contains($host, 'pinduoduo.com') || str_contains($host, 'yangkeduo.com')) return 'Pinduoduo';
    if (str_contains($host, 'aliexpress.com')) return 'AliExpress';
    if (str_contains($host, 'alibaba.com')) return 'Alibaba';
    return 'Other';
}

/**
 * Attempt permitted public metadata extraction (+ optional Gemini structuring if GEMINI_API_KEY is set).
 *
 * @return array{ok: bool, marketplace: string, fields: array, provenance: array, warnings: array, message: string}
 */
function marketplace_extract_url(string $url): array
{
    $url = trim($url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
        return [
            'ok' => false,
            'marketplace' => 'Other',
            'fields' => [],
            'provenance' => [],
            'warnings' => ['Please enter a valid http:// or https:// product URL.'],
            'message' => 'Invalid URL.',
        ];
    }

    $marketplace = marketplace_detect_from_url($url);
    $fields = [
        'source_marketplace' => $marketplace,
        'product_name'       => null,
        'brand'              => null,
        'original_price_rmb' => null,
        'product_notes'      => null,
        'image_url'          => null,
        'demand_assessment'  => null,
        'risk_assessment'    => null,
    ];
    $provenance = ['source_marketplace' => 'extracted'];
    $warnings   = [];

    $html = '';
    $httpCode = 0;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; JinishpotroResearchBot/1.0)',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (is_string($resp)) {
            $html = $resp;
        }
        curl_close($ch);
    }

    $lowerHtml = strtolower($html);
    $isGated = $httpCode === 401 || $httpCode === 403 || $httpCode === 429
        || str_contains($lowerHtml, 'captcha')
        || str_contains($lowerHtml, 'verify you are human')
        || str_contains($lowerHtml, 'punish')
        || ($marketplace === '1688' && str_contains($lowerHtml, 'login.1688.com'))
        || ($marketplace === 'Taobao' && str_contains($lowerHtml, 'login.taobao.com'));

    if ($html === '' || $isGated) {
        $warnings[] = "{$marketplace} blocked automated public fetch or requires login/CAPTCHA (HTTP {$httpCode}). Please enter details manually or upload a product screenshot.";
        return [
            'ok' => true,
            'marketplace' => $marketplace,
            'fields' => $fields,
            'provenance' => $provenance,
            'warnings' => $warnings,
            'message' => "Detected {$marketplace}. Public page gated — manual entry or screenshot required.",
        ];
    }

    // Parse OpenGraph / meta / title safely
    $libxmlPrev = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($libxmlPrev);

    $xpath = new DOMXPath($dom);
    $ogTitle = '';
    $ogDesc  = '';
    $ogImg   = '';

    foreach ($xpath->query('//meta[@property or @name]') as $meta) {
        $prop = strtolower(trim((string)($meta->getAttribute('property') ?: $meta->getAttribute('name'))));
        $val  = trim((string)$meta->getAttribute('content'));
        if ($val === '') continue;
        if (($prop === 'og:title' || $prop === 'twitter:title') && $ogTitle === '') $ogTitle = $val;
        if (($prop === 'og:description' || $prop === 'description') && $ogDesc === '') $ogDesc = $val;
        if (($prop === 'og:image' || $prop === 'twitter:image') && $ogImg === '') $ogImg = $val;
    }

    if ($ogTitle === '') {
        $titleNodes = $xpath->query('//title');
        if ($titleNodes && $titleNodes->length > 0) {
            $ogTitle = trim((string)$titleNodes->item(0)->textContent);
        }
    }

    if ($ogTitle !== '') {
        $fields['product_name'] = mb_substr($ogTitle, 0, 190);
        $provenance['product_name'] = 'extracted';
    } else {
        $provenance['product_name'] = 'unavailable';
    }

    if ($ogDesc !== '') {
        $fields['product_notes'] = mb_substr($ogDesc, 0, 1000);
        $provenance['product_notes'] = 'extracted';
    }

    if ($ogImg !== '' && filter_var($ogImg, FILTER_VALIDATE_URL)) {
        $fields['image_url'] = $ogImg;
        $provenance['image_url'] = 'extracted';
    }

    // Optional Gemini AI structuring (only if GEMINI_API_KEY is configured and we have extracted text)
    $geminiKey = function_exists('env') ? trim((string)env('GEMINI_API_KEY', '')) : '';
    if ($geminiKey !== '' && ($ogTitle !== '' || $ogDesc !== '') && function_exists('curl_init')) {
        $prompt = "You are a Bangladesh e-commerce product research analyst for Jinishpotro.store. "
            . "Given ONLY the extracted marketplace text below, return a JSON object with keys: "
            . "clean_title (English, max 120 chars), brand (or null if unknown), "
            . "demand_assessment (1-2 concise sentences for Bangladesh market), "
            . "risk_assessment (1-2 concise sentences on shipping/quality/return risks). "
            . "NEVER invent prices, weights, or supplier details not in the text.\n\n"
            . "Marketplace: {$marketplace}\nTitle: {$ogTitle}\nDescription: {$ogDesc}";

        $payload = json_encode([
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => ['responseMimeType' => 'application/json'],
        ]);
        $gCh = curl_init('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=' . urlencode($geminiKey));
        curl_setopt_array($gCh, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $gResp = curl_exec($gCh);
        curl_close($gCh);

        if (is_string($gResp)) {
            $gJson = json_decode($gResp, true);
            $aiText = $gJson['candidates'][0]['content']['parts'][0]['text'] ?? '';
            $aiData = json_decode((string)$aiText, true);
            if (is_array($aiData)) {
                if (!empty($aiData['clean_title'])) {
                    $fields['product_name'] = mb_substr((string)$aiData['clean_title'], 0, 190);
                    $provenance['product_name'] = 'ai_inferred';
                }
                if (!empty($aiData['brand'])) {
                    $fields['brand'] = mb_substr((string)$aiData['brand'], 0, 90);
                    $provenance['brand'] = 'ai_inferred';
                }
                if (!empty($aiData['demand_assessment'])) {
                    $fields['demand_assessment'] = (string)$aiData['demand_assessment'];
                    $provenance['demand_assessment'] = 'ai_inferred';
                }
                if (!empty($aiData['risk_assessment'])) {
                    $fields['risk_assessment'] = (string)$aiData['risk_assessment'];
                    $provenance['risk_assessment'] = 'ai_inferred';
                }
            }
        }
    }

    if ($fields['original_price_rmb'] === null) {
        $provenance['original_price_rmb'] = 'unavailable';
        $warnings[] = 'Original RMB price could not be verified from public metadata — please enter manually.';
    }

    return [
        'ok'          => true,
        'marketplace' => $marketplace,
        'fields'      => $fields,
        'provenance'  => $provenance,
        'warnings'    => $warnings,
        'message'     => "Extracted public metadata from {$marketplace}. Review fields before saving.",
    ];
}
