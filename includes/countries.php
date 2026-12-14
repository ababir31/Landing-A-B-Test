<?php
/**
 * Country data for the Landing A/B Test plugin.
 *
 * -----------------------------------------------------------------------------
 *  What this file is
 * -----------------------------------------------------------------------------
 *  A pure data provider — no classes, no hooks fired on load, just two helper
 *  functions used by the admin picker and by the "Current configuration" card.
 *
 *  The list below is the complete ISO 3166-1 alpha-2 country list (as of the
 *  2024 revision, ~249 entries). This is the same code scheme the country
 *  database (DB-IP, read via the GeoIP2 reader) returns from `$record->country->isoCode`, so no mapping
 *  layer is needed between what the admin picks and what the Redirector sees
 *  at runtime.
 *
 * -----------------------------------------------------------------------------
 *  Organisation of the array
 * -----------------------------------------------------------------------------
 *  The entries are grouped by UN geoscheme subregion (Africa first, then
 *  Americas → Asia → Europe → Oceania → Territories). Within each subregion
 *  entries are alphabetised by English name. This order IS the order the
 *  <select> renders, so admins can scroll by region to find a country
 *  without hunting through a 249-item flat list.
 *
 * -----------------------------------------------------------------------------
 *  Notes on which codes are included
 * -----------------------------------------------------------------------------
 *  - All current ISO 3166-1 alpha-2 codes the country database can return.
 *  - Updated English names per the most recent ISO revisions:
 *      * "Czechia"        (not "Czech Republic")
 *      * "Eswatini"       (not "Swaziland")
 *      * "North Macedonia"(not "Macedonia")
 *      * "Cabo Verde"     (not "Cape Verde")
 *      * "Türkiye" aliased as "Turkey" for recognizability
 *  - Kosovo (XK) is intentionally omitted — it's a user-assigned code, not
 *    official ISO. Admins who need it can add it via the labt_country_list
 *    filter (see below).
 *
 * -----------------------------------------------------------------------------
 *  How to add or remove countries
 * -----------------------------------------------------------------------------
 *  OPTION 1 — Edit the array in labt_get_country_list() below. Fine for a
 *             fork; changes survive forever but you have to redo them on
 *             any future plugin update.
 *
 *  OPTION 2 — Use the filter from another plugin or your theme's
 *             functions.php (recommended for site-specific overrides):
 *
 *             add_filter( 'labt_country_list', function ( $list ) {
 *                 $list['XK'] = 'Kosovo';   // add
 *                 unset( $list['RU'] );     // remove
 *                 return $list;
 *             } );
 *
 *  Codes that are in the saved option but NOT in the list at read time are
 *  gracefully ignored by LABT_Settings::sanitize_options(), so pruning the
 *  list is safe.
 *
 * @package Landing_AB_Test
 */

// Hard block direct requests to this file.
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'labt_get_country_list' ) ) {
	/**
	 * Returns the list of countries available in the admin picker.
	 *
	 * Keys are ISO 3166-1 alpha-2 codes, values are human-readable English
	 * names. The array is passed through the `labt_country_list` filter so
	 * third parties can add or remove entries without touching this file.
	 *
	 * The order of entries IS the display order in the admin <select>.
	 * See the file-level docblock above for the grouping convention.
	 *
	 * @return array<string,string> code => name
	 */
	function labt_get_country_list() {
		$countries = array(

			// -----------------------------------------------------------------
			//  AFRICA
			// -----------------------------------------------------------------
			'DZ' => 'Algeria',
			'AO' => 'Angola',
			'BJ' => 'Benin',
			'BW' => 'Botswana',
			'BF' => 'Burkina Faso',
			'BI' => 'Burundi',
			'CV' => 'Cabo Verde',
			'CM' => 'Cameroon',
			'CF' => 'Central African Republic',
			'TD' => 'Chad',
			'KM' => 'Comoros',
			'CG' => 'Congo',
			'CD' => 'Congo (Democratic Republic)',
			'CI' => "Côte d'Ivoire",
			'DJ' => 'Djibouti',
			'EG' => 'Egypt',
			'GQ' => 'Equatorial Guinea',
			'ER' => 'Eritrea',
			'SZ' => 'Eswatini',
			'ET' => 'Ethiopia',
			'GA' => 'Gabon',
			'GM' => 'Gambia',
			'GH' => 'Ghana',
			'GN' => 'Guinea',
			'GW' => 'Guinea-Bissau',
			'KE' => 'Kenya',
			'LS' => 'Lesotho',
			'LR' => 'Liberia',
			'LY' => 'Libya',
			'MG' => 'Madagascar',
			'MW' => 'Malawi',
			'ML' => 'Mali',
			'MR' => 'Mauritania',
			'MU' => 'Mauritius',
			'YT' => 'Mayotte',
			'MA' => 'Morocco',
			'MZ' => 'Mozambique',
			'NA' => 'Namibia',
			'NE' => 'Niger',
			'NG' => 'Nigeria',
			'RE' => 'Réunion',
			'RW' => 'Rwanda',
			'SH' => 'Saint Helena, Ascension and Tristan da Cunha',
			'ST' => 'São Tomé and Príncipe',
			'SN' => 'Senegal',
			'SC' => 'Seychelles',
			'SL' => 'Sierra Leone',
			'SO' => 'Somalia',
			'ZA' => 'South Africa',
			'SS' => 'South Sudan',
			'SD' => 'Sudan',
			'TZ' => 'Tanzania',
			'TG' => 'Togo',
			'TN' => 'Tunisia',
			'UG' => 'Uganda',
			'EH' => 'Western Sahara',
			'ZM' => 'Zambia',
			'ZW' => 'Zimbabwe',

			// -----------------------------------------------------------------
			//  AMERICAS — Northern America
			// -----------------------------------------------------------------
			'BM' => 'Bermuda',
			'CA' => 'Canada',
			'GL' => 'Greenland',
			'PM' => 'Saint Pierre and Miquelon',
			'US' => 'United States',

			// -----------------------------------------------------------------
			//  AMERICAS — Central America
			// -----------------------------------------------------------------
			'BZ' => 'Belize',
			'CR' => 'Costa Rica',
			'SV' => 'El Salvador',
			'GT' => 'Guatemala',
			'HN' => 'Honduras',
			'MX' => 'Mexico',
			'NI' => 'Nicaragua',
			'PA' => 'Panama',

			// -----------------------------------------------------------------
			//  AMERICAS — Caribbean
			// -----------------------------------------------------------------
			'AI' => 'Anguilla',
			'AG' => 'Antigua and Barbuda',
			'AW' => 'Aruba',
			'BS' => 'Bahamas',
			'BB' => 'Barbados',
			'BQ' => 'Bonaire, Sint Eustatius and Saba',
			'VG' => 'British Virgin Islands',
			'KY' => 'Cayman Islands',
			'CU' => 'Cuba',
			'CW' => 'Curaçao',
			'DM' => 'Dominica',
			'DO' => 'Dominican Republic',
			'GD' => 'Grenada',
			'GP' => 'Guadeloupe',
			'HT' => 'Haiti',
			'JM' => 'Jamaica',
			'MQ' => 'Martinique',
			'MS' => 'Montserrat',
			'PR' => 'Puerto Rico',
			'BL' => 'Saint Barthélemy',
			'KN' => 'Saint Kitts and Nevis',
			'LC' => 'Saint Lucia',
			'MF' => 'Saint Martin (French part)',
			'VC' => 'Saint Vincent and the Grenadines',
			'SX' => 'Sint Maarten (Dutch part)',
			'TT' => 'Trinidad and Tobago',
			'TC' => 'Turks and Caicos Islands',
			'VI' => 'U.S. Virgin Islands',

			// -----------------------------------------------------------------
			//  AMERICAS — South America
			// -----------------------------------------------------------------
			'AR' => 'Argentina',
			'BO' => 'Bolivia',
			'BR' => 'Brazil',
			'CL' => 'Chile',
			'CO' => 'Colombia',
			'EC' => 'Ecuador',
			'FK' => 'Falkland Islands',
			'GF' => 'French Guiana',
			'GY' => 'Guyana',
			'PY' => 'Paraguay',
			'PE' => 'Peru',
			'SR' => 'Suriname',
			'UY' => 'Uruguay',
			'VE' => 'Venezuela',

			// -----------------------------------------------------------------
			//  ASIA — Central
			// -----------------------------------------------------------------
			'KZ' => 'Kazakhstan',
			'KG' => 'Kyrgyzstan',
			'TJ' => 'Tajikistan',
			'TM' => 'Turkmenistan',
			'UZ' => 'Uzbekistan',

			// -----------------------------------------------------------------
			//  ASIA — East
			// -----------------------------------------------------------------
			'CN' => 'China',
			'HK' => 'Hong Kong',
			'JP' => 'Japan',
			'MO' => 'Macao',
			'MN' => 'Mongolia',
			'KP' => 'North Korea',
			'KR' => 'South Korea',
			'TW' => 'Taiwan',

			// -----------------------------------------------------------------
			//  ASIA — South
			// -----------------------------------------------------------------
			'AF' => 'Afghanistan',
			'BD' => 'Bangladesh',
			'BT' => 'Bhutan',
			'IN' => 'India',
			'IR' => 'Iran',
			'MV' => 'Maldives',
			'NP' => 'Nepal',
			'PK' => 'Pakistan',
			'LK' => 'Sri Lanka',

			// -----------------------------------------------------------------
			//  ASIA — Southeast
			// -----------------------------------------------------------------
			'BN' => 'Brunei',
			'KH' => 'Cambodia',
			'ID' => 'Indonesia',
			'LA' => 'Laos',
			'MY' => 'Malaysia',
			'MM' => 'Myanmar',
			'PH' => 'Philippines',
			'SG' => 'Singapore',
			'TH' => 'Thailand',
			'TL' => 'Timor-Leste',
			'VN' => 'Vietnam',

			// -----------------------------------------------------------------
			//  ASIA — Western (Middle East)
			// -----------------------------------------------------------------
			'AM' => 'Armenia',
			'AZ' => 'Azerbaijan',
			'BH' => 'Bahrain',
			'CY' => 'Cyprus',
			'GE' => 'Georgia',
			'IQ' => 'Iraq',
			'IL' => 'Israel',
			'JO' => 'Jordan',
			'KW' => 'Kuwait',
			'LB' => 'Lebanon',
			'OM' => 'Oman',
			'PS' => 'Palestine',
			'QA' => 'Qatar',
			'SA' => 'Saudi Arabia',
			'SY' => 'Syria',
			'TR' => 'Turkey',
			'AE' => 'United Arab Emirates',
			'YE' => 'Yemen',

			// -----------------------------------------------------------------
			//  EUROPE — Eastern
			// -----------------------------------------------------------------
			'BY' => 'Belarus',
			'BG' => 'Bulgaria',
			'CZ' => 'Czechia',
			'HU' => 'Hungary',
			'MD' => 'Moldova',
			'PL' => 'Poland',
			'RO' => 'Romania',
			'RU' => 'Russia',
			'SK' => 'Slovakia',
			'UA' => 'Ukraine',

			// -----------------------------------------------------------------
			//  EUROPE — Northern
			// -----------------------------------------------------------------
			'AX' => 'Åland Islands',
			'DK' => 'Denmark',
			'EE' => 'Estonia',
			'FO' => 'Faroe Islands',
			'FI' => 'Finland',
			'GG' => 'Guernsey',
			'IS' => 'Iceland',
			'IE' => 'Ireland',
			'IM' => 'Isle of Man',
			'JE' => 'Jersey',
			'LV' => 'Latvia',
			'LT' => 'Lithuania',
			'NO' => 'Norway',
			'SJ' => 'Svalbard and Jan Mayen',
			'SE' => 'Sweden',
			'GB' => 'United Kingdom',

			// -----------------------------------------------------------------
			//  EUROPE — Southern
			// -----------------------------------------------------------------
			'AL' => 'Albania',
			'AD' => 'Andorra',
			'BA' => 'Bosnia and Herzegovina',
			'HR' => 'Croatia',
			'GI' => 'Gibraltar',
			'GR' => 'Greece',
			'VA' => 'Holy See (Vatican City)',
			'IT' => 'Italy',
			'MT' => 'Malta',
			'ME' => 'Montenegro',
			'MK' => 'North Macedonia',
			'PT' => 'Portugal',
			'SM' => 'San Marino',
			'RS' => 'Serbia',
			'SI' => 'Slovenia',
			'ES' => 'Spain',

			// -----------------------------------------------------------------
			//  EUROPE — Western
			// -----------------------------------------------------------------
			'AT' => 'Austria',
			'BE' => 'Belgium',
			'FR' => 'France',
			'DE' => 'Germany',
			'LI' => 'Liechtenstein',
			'LU' => 'Luxembourg',
			'MC' => 'Monaco',
			'NL' => 'Netherlands',
			'CH' => 'Switzerland',

			// -----------------------------------------------------------------
			//  OCEANIA
			// -----------------------------------------------------------------
			'AS' => 'American Samoa',
			'AU' => 'Australia',
			'CK' => 'Cook Islands',
			'FJ' => 'Fiji',
			'PF' => 'French Polynesia',
			'GU' => 'Guam',
			'KI' => 'Kiribati',
			'MH' => 'Marshall Islands',
			'FM' => 'Micronesia',
			'NR' => 'Nauru',
			'NC' => 'New Caledonia',
			'NZ' => 'New Zealand',
			'NU' => 'Niue',
			'NF' => 'Norfolk Island',
			'MP' => 'Northern Mariana Islands',
			'PW' => 'Palau',
			'PG' => 'Papua New Guinea',
			'PN' => 'Pitcairn',
			'WS' => 'Samoa',
			'SB' => 'Solomon Islands',
			'TK' => 'Tokelau',
			'TO' => 'Tonga',
			'TV' => 'Tuvalu',
			'VU' => 'Vanuatu',
			'WF' => 'Wallis and Futuna',

			// -----------------------------------------------------------------
			//  TERRITORIES & OTHER
			//  (Rarely-visited territories, Antarctica, outlying islands.
			//  Kept at the bottom so they don't clutter the top of the picker.)
			// -----------------------------------------------------------------
			'AQ' => 'Antarctica',
			'BV' => 'Bouvet Island',
			'IO' => 'British Indian Ocean Territory',
			'CX' => 'Christmas Island',
			'CC' => 'Cocos (Keeling) Islands',
			'TF' => 'French Southern Territories',
			'HM' => 'Heard Island and McDonald Islands',
			'GS' => 'South Georgia and the South Sandwich Islands',
			'UM' => 'U.S. Minor Outlying Islands',
		);

		/**
		 * Filter the admin country picker list.
		 *
		 * Allows other plugins/themes to add, remove, or rename entries
		 * without having to fork this file. Keys MUST remain ISO 3166-1
		 * alpha-2 codes — the Redirector matches cookies and database
		 * lookups against raw keys.
		 *
		 * @param array<string,string> $countries ISO code => English name.
		 */
		return apply_filters( 'labt_country_list', $countries );
	}
}

if ( ! function_exists( 'labt_format_country_codes' ) ) {
	/**
	 * Converts an array of ISO codes into "Country Name (XX)" strings.
	 *
	 * Used by the admin "Current configuration" summary so the saved codes
	 * read as human text instead of a bare "US, GB, DE".
	 *
	 * If a stored code is no longer in the picker list (e.g. the admin
	 * removed it via the labt_country_list filter after saving), we fall
	 * back to the raw code rather than hiding the entry entirely — so the
	 * admin can still see what was saved and clean it up.
	 *
	 * @param string[] $codes List of ISO 3166-1 alpha-2 codes.
	 * @return string[]       Human-readable labels, one per input code.
	 */
	function labt_format_country_codes( array $codes ) {
		$list = labt_get_country_list();
		$out  = array();
		foreach ( $codes as $code ) {
			$out[] = isset( $list[ $code ] ) ? $list[ $code ] . ' (' . $code . ')' : $code;
		}
		return $out;
	}
}
