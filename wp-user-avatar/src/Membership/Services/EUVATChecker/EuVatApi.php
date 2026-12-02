<?php

namespace ProfilePress\Core\Membership\Services\EUVATChecker;


use ProfilePress\Core\Membership\Services\TaxService;

class EuVatApi
{
    const API_URL = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

    // short enough that a slow VIES leaves time for the payment itself within PHP's max execution time.
    const TIMEOUT = 7;

    // how long answers are kept. Invalid ones for less: a newly registered number can take a while to reach VIES.
    const VALID_CACHE = DAY_IN_SECONDS;
    const INVALID_CACHE = HOUR_IN_SECONDS;

    // how long a country whose VIES service failed is not asked again: every checkout would otherwise wait for it
    // and fail.
    const OUTAGE_CACHE = 5 * MINUTE_IN_SECONDS;

    // VIES error codes that mean the service, not the number, failed.
    const OUTAGE_CODES = ['MS_UNAVAILABLE', 'SERVICE_UNAVAILABLE', 'TIMEOUT'];

    // VIES error codes for too many requests. Like a 429 reply, they fail the check but don't mark the country down:
    // anyone can cause them by sending many numbers to the order review, which would then block every VAT number
    // checkout in that country for OUTAGE_CACHE. They come back at once, so there is no wait to save either.
    const THROTTLE_CODES = ['MS_MAX_CONCURRENT_REQ', 'GLOBAL_MAX_CONCURRENT_REQ'];

    /**
     * Check a VAT number against the supplied country code.
     *
     * @param string $vat_number The VAT number to check.
     * @param string $country_code The country code.
     *
     * @return  EUVATAPIResponse
     */
    public static function check_vat($vat_number, $country_code)
    {
        $result = new EuVatApiResponse($vat_number, $country_code);

        if ( ! $vat_number) {
            $result->error = EuVatApiResponse::NO_VAT_NUMBER;

            return $result;
        }

        if ( ! $country_code) {

            $result->error = EuVatApiResponse::NO_COUNTRY_CODE;

            return $result;
        }

        // Check country is in the EU, or the number is a Northern Ireland (XI) one, which VIES checks too.
        if ( ! in_array($country_code, self::get_eu_countries(), true) && ! ('GB' === $country_code && self::is_northern_ireland_number($vat_number))) {
            $result->error = EuVatApiResponse::INVALID_COUNTRY_CODE;

            return $result;
        }

        // Sanitize VAT number (remove white space, etc).
        $vat_number = str_replace([' ', '.', '-'], '', strtoupper($vat_number));

        $vat_prefix_for_country = self::get_vat_number_prefix($country_code);

        $vat_number = self::strip_vat_number_prefix($vat_number, $country_code, $vat_prefix_for_country);

        // the number has another EU country's prefix.
        if (false === $vat_number) {
            $result->error = EuVatApiResponse::VAT_NUMBER_INVALID_FOR_COUNTRY;

            return $result;
        }

        // no EU VAT number is longer than 12 characters after its prefix, and they're digits and letters (with + or *
        // in some Irish ones). Anything else is rejected without asking VIES.
        if ( ! preg_match('/^[0-9A-Z+*]{1,12}$/', $vat_number)) {
            $result->error = EuVatApiResponse::INVALID_VAT_NUMBER;

            return $result;
        }

        $result = self::vies_request($result, $vat_number, $country_code, $vat_prefix_for_country);

        // Catch all for invalid VAT number if no error set.
        if ( ! $result->is_valid() && empty($result->error)) {
            $result->error = EuVatApiResponse::INVALID_VAT_NUMBER;
        }

        return $result;
    }

    /**
     * Checks the VAT number with the VIES REST API.
     *
     * Replaces the old SOAP API, which needed PHP's SOAP extension and often failed with SOAP faults.
     *
     * @param EuVatApiResponse $result
     * @param string $vat_number
     * @param string $country_code
     * @param string $vat_prefix_for_country
     *
     * @return EuVatApiResponse
     */
    private static function vies_request($result, $vat_number, $country_code, $vat_prefix_for_country)
    {
        $cache_key = 'ppress_eu_vat_vies_rest_' . md5($country_code . '_' . $vat_number . '_' . $vat_prefix_for_country);

        $response = get_transient($cache_key);

        if ( ! is_array($response)) {

            $outage_key = 'ppress_eu_vat_vies_down_' . $vat_prefix_for_country;

            $response = get_transient($outage_key);

            if ( ! is_string($response) || '' === $response) {

                $response = self::fetch($vat_number, $vat_prefix_for_country);

                if (isset($response['error'])) {
                    // only when the service itself failed: fail fast for this country for a few minutes. Not for
                    // any other error, which a number could be crafted to cause, blocking the whole country.
                    if ($response['outage']) {
                        set_transient($outage_key, $response['error'], self::OUTAGE_CACHE);
                    }

                    $response = $response['error'];
                }
            }

            if (is_string($response)) {
                $result->error = self::map_error_code($response);

                return $result;
            }

            set_transient($cache_key, $response, $response['valid'] ? self::VALID_CACHE : self::INVALID_CACHE);
        }

        $result->valid = filter_var(ppress_var($response, 'valid', false), FILTER_VALIDATE_BOOLEAN);

        $name    = trim((string)ppress_var($response, 'name', ''));
        $address = trim((string)ppress_var($response, 'address', ''));

        // 3 dashes are returned in name and address field if not found
        if ($name !== '' && '---' !== $name) {
            $result->name = $name;
        }

        if ($address !== '' && '---' !== $address) {
            $address = explode("\n", $address);

            // Add country code to address
            $address[] = $country_code;

            $result->address = implode(', ', array_filter(array_map('trim', $address)));
        }

        return $result;
    }

    /**
     * Sends the request to VIES.
     *
     * @param string $vat_number VAT number without its country prefix.
     * @param string $vat_prefix VAT country prefix, e.g. EL for Greece.
     *
     * @return array The VAT number details: valid, name and address. Or, on failure, the error: a VIES error code (or
     *               INVALID_REPLY for a reply that isn't one) and whether the service itself failed (outage): a
     *               connection failure, a 5xx reply, or one of OUTAGE_CODES whatever the status, since those codes
     *               describe the service, not the number. A 429 reply or one of THROTTLE_CODES is never an outage
     *               (see THROTTLE_CODES), and nor is any other 4xx reply: it can be about the number sent.
     */
    private static function fetch($vat_number, $vat_prefix)
    {
        $response = wp_remote_post(self::API_URL, [
            'timeout' => self::TIMEOUT,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'    => wp_json_encode([
                'countryCode' => $vat_prefix,
                'vatNumber'   => $vat_number,
            ]),
        ]);

        if (is_wp_error($response)) return ['error' => 'SERVICE_UNAVAILABLE', 'outage' => true];

        $status = (int)wp_remote_retrieve_response_code($response);

        $error = function ($code) use ($status) {
            return [
                'error'  => $code,
                'outage' => 429 !== $status && ! in_array($code, self::THROTTLE_CODES, true) &&
                            ($status >= 500 || in_array($code, self::OUTAGE_CODES, true)),
            ];
        };

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ( ! is_array($body)) return $error('INVALID_REPLY');

        // validation and server errors come back as {"actionSucceed": false, "errorWrappers": [{"error": "INVALID_INPUT"}]}
        if ( ! empty($body['errorWrappers']) && is_array($body['errorWrappers'])) {
            $first = reset($body['errorWrappers']);
            $code  = is_array($first) ? ppress_var($first, 'error', '') : '';

            return $error(is_string($code) && '' !== $code ? $code : 'INVALID_REPLY');
        }

        if ($status < 200 || $status >= 300 || ! isset($body['valid'])) return $error('INVALID_REPLY');

        // the lookup went through but VIES couldn't answer, e.g. MS_UNAVAILABLE when a member state's service is down.
        $user_error = isset($body['userError']) ? (string)$body['userError'] : '';

        if ( ! in_array($user_error, ['', 'VALID', 'INVALID'], true)) return $error($user_error);

        return [
            'valid'   => (bool)$body['valid'],
            'name'    => isset($body['name']) ? (string)$body['name'] : '',
            'address' => isset($body['address']) ? (string)$body['address'] : '',
        ];
    }

    /**
     * @param string $vies_error
     *
     * @return int
     */
    private static function map_error_code($vies_error)
    {
        // other codes (MS_UNAVAILABLE, TIMEOUT, MS_MAX_CONCURRENT_REQ etc.) mean VIES couldn't check the number right now.
        if ('INVALID_INPUT' === $vies_error) {
            return EuVatApiResponse::INVALID_INPUT;
        }

        return EuVatApiResponse::API_ERROR;
    }

    /**
     * Removes the country prefix from a VAT number. Customers can enter the number with or without it.
     *
     * @param string $vat_number Uppercase, without spaces, dots or dashes.
     * @param string $country_code
     * @param string $vat_prefix_for_country
     *
     * @return string|false The number without its prefix, or false if it has another EU country's prefix.
     */
    private static function strip_vat_number_prefix($vat_number, $country_code, $vat_prefix_for_country)
    {
        // French numbers are a two character key, which can be letters, and nine digits, e.g. "AB123456789". In that
        // shape the first two characters are the key, never a prefix, even when they read "FR" or "DE".
        if ('FR' === $vat_prefix_for_country && preg_match('/^[A-Z0-9]{2}\d{9}$/', $vat_number)) {
            return $vat_number;
        }

        $typed_prefix = substr($vat_number, 0, 2);

        // GR is the country code, but Greek VAT numbers use EL. Accept both.
        $accepted_prefixes = 'GR' === $country_code ? [$vat_prefix_for_country, 'GR'] : [$vat_prefix_for_country];

        if (in_array($typed_prefix, $accepted_prefixes, true)) {
            return (string)substr($vat_number, 2);
        }

        if ( ! in_array($typed_prefix, self::get_vat_number_prefixes(), true)) {
            return $vat_number;
        }

        return false;
    }

    /**
     * The VAT number prefixes of EU countries.
     *
     * @return string[]
     */
    private static function get_vat_number_prefixes()
    {
        return array_map([__CLASS__, 'get_vat_number_prefix'], self::get_eu_countries());
    }

    /**
     * Return the vat number prefix.
     *
     * @param string $country
     *
     * @return string
     */
    private static function get_vat_number_prefix($country)
    {
        switch ($country) {
            // Greek VAT numbers begin with EL, not GR.
            case 'GR' :
                $vat_prefix = 'EL';
                break;
            // Monaco businesses have French VAT numbers.
            case 'MC' :
                $vat_prefix = 'FR';
                break;
            // UK customers can use a Northern Ireland (XI) number, which VIES checks.
            case 'GB' :
                $vat_prefix = 'XI';
                break;
            default :
                $vat_prefix = $country;
                break;
        }

        return $vat_prefix;
    }

    /**
     * Whether a VAT number is a Northern Ireland one: XI followed by the number. Northern Ireland businesses use
     * them for trade with the EU, and VIES checks them.
     *
     * @param string $vat_number
     *
     * @return bool
     */
    public static function is_northern_ireland_number($vat_number)
    {
        return 0 === strpos(str_replace([' ', '.', '-'], '', strtoupper((string)$vat_number)), 'XI');
    }

    private static function get_eu_countries()
    {
        return TaxService::init()->get_eu_countries();
    }
}
