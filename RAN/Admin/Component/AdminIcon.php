<?php
/**
 * Static server-rendered admin icon primitive and safe extension brand renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

use RAN\Extension\ExtensionMetadata;

/**
 * Renders Booster Core's static decorative SVG icon set, entity identity marks,
 * and contrast-guarded extension brand marks without runtime JS icon bundles.
 *
 * Keeps NoticeIcon focused on 24x24 status/notice semantics while owning:
 * - 8 Booster-owned 24x24 stroke domain/tool glyphs,
 * - 2 Series 0100 24x24 two-tone filled role fallback glyphs (git-host, migrator),
 * - 33 crisp 16x16 filled marks (Primer Octicons),
 * - validated path-list SVG construction from RAN\Extension\ExtensionMetadata
 *   with a 3-case contrast-guarded color model (never accepting raw SVG XML),
 * - the 40x40 single-icon entity identity mark,
 * - the 128x128 Series 0100 no-artwork fallback tile, and
 * - one per-page <template> for JS-toggled eye/eye-off and close chrome icons.
 */
final class AdminIcon {

	public const string TEMPLATE_ID = 'ran-booster-admin-icons';

	public const string FALLBACK_PROVIDER = 'git-host';
	public const string FALLBACK_MIGRATOR = 'migrator';
	public const string FALLBACK_ADDON    = 'extensions';

	private const float MIN_NON_TEXT_CONTRAST        = 3.0;
	private const string CANVAS_HEX                  = '#f0f0f1';
	private const string TILE_FIELD_HEX              = '#f2efe5';
	private const string EXTENSION_TILE_FALLBACK_HEX = '#10364e';
	private const string TILE_HATCH_PATH             = 'M0 10L10 0M7.5 10L17.5 0M15 10L25 0M22.5 10L32.5 0M30 10L40 0M37.5 10L47.5 0M45 10L55 0M52.5 10L62.5 0M60 10L70 0';

	/**
	 * Icon keys emitted in the per-page toggle template for JS-managed controls.
	 *
	 * @var list<string>
	 */
	public const array TOGGLE_ICONS = array( 'eye', 'eye-off', 'close' );

	/**
	 * 16x16 filled vector glyphs: Primer Octicons (MIT).
	 *
	 * @var array<string, list<string>>
	 */
	private const array FILLED_16_PATHS = array(
		'repo'          => array(
			'M5.45 5.154A4.25 4.25 0 0 0 9.25 7.5h1.378a2.251 2.251 0 1 1 0 1.5H9.25A5.734 5.734 0 0 1 5 7.123v3.505a2.25 2.25 0 1 1-1.5 0V5.372a2.25 2.25 0 1 1 1.95-.218ZM4.25 13.5a.75.75 0 1 0 0-1.5.75.75 0 0 0 0 1.5Zm8.5-4.5a.75.75 0 1 0 0-1.5.75.75 0 0 0 0 1.5ZM5 3.25a.75.75 0 1 0 0 .005V3.25Z',
		),
		'broadcast'     => array(
			'M8.75 8.582v5.668a.75.75 0 0 1-1.5 0V8.582a1.75 1.75 0 1 1 1.5 0Zm3.983-7.125a.75.75 0 0 1 1.06.026A7.976 7.976 0 0 1 16 7c0 2.139-.84 4.083-2.207 5.517a.75.75 0 1 1-1.086-1.034A6.474 6.474 0 0 0 14.5 7a6.474 6.474 0 0 0-1.793-4.483.75.75 0 0 1 .026-1.06Zm-9.466 0c.3.286.312.76.026 1.06A6.474 6.474 0 0 0 1.5 7a6.47 6.47 0 0 0 1.793 4.483.75.75 0 0 1-1.086 1.034A7.973 7.973 0 0 1 0 7c0-2.139.84-4.083 2.207-5.517a.75.75 0 0 1 1.06-.026Zm8.556 2.321A4.988 4.988 0 0 1 13 7a4.988 4.988 0 0 1-1.177 3.222.75.75 0 1 1-1.146-.967A3.487 3.487 0 0 0 11.5 7c0-.86-.309-1.645-.823-2.255a.75.75 0 0 1 1.146-.967Zm-6.492.958A3.48 3.48 0 0 0 4.5 7a3.48 3.48 0 0 0 .823 2.255.75.75 0 0 1-1.146.967A4.981 4.981 0 0 1 3 7a4.982 4.982 0 0 1 1.188-3.236.75.75 0 1 1 1.143.972Z',
		),
		'git-branch'    => array(
			'M9.5 3.25a2.25 2.25 0 1 1 3 2.122V6A2.5 2.5 0 0 1 10 8.5H6a1 1 0 0 0-1 1v1.128a2.251 2.251 0 1 1-1.5 0V5.372a2.25 2.25 0 1 1 1.5 0v1.836A2.493 2.493 0 0 1 6 7h4a1 1 0 0 0 1-1v-.628A2.25 2.25 0 0 1 9.5 3.25Zm-6 0a.75.75 0 1 0 1.5 0 .75.75 0 0 0-1.5 0Zm8.25-.75a.75.75 0 1 0 0 1.5.75.75 0 0 0 0-1.5ZM4.25 12a.75.75 0 1 0 0 1.5.75.75 0 0 0 0-1.5Z',
		),
		'tag'           => array(
			'M1 7.775V2.75C1 1.784 1.784 1 2.75 1h5.025c.464 0 .91.184 1.238.513l6.25 6.25a1.75 1.75 0 0 1 0 2.474l-5.026 5.026a1.75 1.75 0 0 1-2.474 0l-6.25-6.25A1.752 1.752 0 0 1 1 7.775Zm1.5 0c0 .066.026.13.073.177l6.25 6.25a.25.25 0 0 0 .354 0l5.025-5.025a.25.25 0 0 0 0-.354l-6.25-6.25a.25.25 0 0 0-.177-.073H2.75a.25.25 0 0 0-.25.25ZM6 5a1 1 0 1 1 0 2 1 1 0 0 1 0-2Z',
		),
		'issue-opened'  => array(
			'M8 9.5a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z',
			'M8 0a8 8 0 1 1 0 16A8 8 0 0 1 8 0ZM1.5 8a6.5 6.5 0 1 0 13 0 6.5 6.5 0 0 0-13 0Z',
		),
		'beaker'        => array(
			'M5 5.782V2.5h-.25a.75.75 0 0 1 0-1.5h6.5a.75.75 0 0 1 0 1.5H11v3.282l3.666 5.76C15.619 13.04 14.543 15 12.767 15H3.233c-1.776 0-2.852-1.96-1.899-3.458Zm-2.4 6.565a.75.75 0 0 0 .633 1.153h9.534a.75.75 0 0 0 .633-1.153L12.225 10.5h-8.45ZM9.5 2.5h-3V6c0 .143-.04.283-.117.403L4.73 9h6.54L9.617 6.403A.746.746 0 0 1 9.5 6Z',
		),
		'key'           => array(
			'M10.5 0a5.499 5.499 0 1 1-1.288 10.848l-.932.932a.749.749 0 0 1-.53.22H7v.75a.749.749 0 0 1-.22.53l-.5.5a.749.749 0 0 1-.53.22H5v.75a.749.749 0 0 1-.22.53l-.5.5a.749.749 0 0 1-.53.22h-2A1.75 1.75 0 0 1 0 14.25v-2c0-.199.079-.389.22-.53l4.932-4.932A5.5 5.5 0 0 1 10.5 0Zm-4 5.5c-.001.431.069.86.205 1.269a.75.75 0 0 1-.181.768L1.5 12.56v1.69c0 .138.112.25.25.25h1.69l.06-.06v-1.19a.75.75 0 0 1 .75-.75h1.19l.06-.06v-1.19a.75.75 0 0 1 .75-.75h1.19l1.023-1.025a.75.75 0 0 1 .768-.18A4 4 0 1 0 6.5 5.5ZM11 6a1 1 0 1 1 0-2 1 1 0 0 1 0 2Z',
		),
		'lock'          => array(
			'M4 4a4 4 0 0 1 8 0v2h.25c.966 0 1.75.784 1.75 1.75v5.5A1.75 1.75 0 0 1 12.25 15h-8.5A1.75 1.75 0 0 1 2 13.25v-5.5C2 6.784 2.784 6 3.75 6H4Zm8.25 3.5h-8.5a.25.25 0 0 0-.25.25v5.5c0 .138.112.25.25.25h8.5a.25.25 0 0 0 .25-.25v-5.5a.25.25 0 0 0-.25-.25ZM10.5 6V4a2.5 2.5 0 1 0-5 0v2Z',
		),
		'history'       => array(
			'm.427 1.927 1.215 1.215a8.002 8.002 0 1 1-1.6 5.685.75.75 0 1 1 1.493-.154 6.5 6.5 0 1 0 1.18-4.458l1.358 1.358A.25.25 0 0 1 3.896 6H.25A.25.25 0 0 1 0 5.75V2.104a.25.25 0 0 1 .427-.177ZM7.75 4a.75.75 0 0 1 .75.75v2.992l2.028.812a.75.75 0 0 1-.557 1.392l-2.5-1A.751.751 0 0 1 7 8.25v-3.5A.75.75 0 0 1 7.75 4Z',
		),
		'pulse'         => array(
			'M6 2c.306 0 .582.187.696.471L10 10.731l1.304-3.26A.751.751 0 0 1 12 7h3.25a.75.75 0 0 1 0 1.5h-2.742l-1.812 4.528a.751.751 0 0 1-1.392 0L6 4.77 4.696 8.03A.75.75 0 0 1 4 8.5H.75a.75.75 0 0 1 0-1.5h2.742l1.812-4.529A.751.751 0 0 1 6 2Z',
		),
		'checklist'     => array(
			'M2.5 1.75v11.5c0 .138.112.25.25.25h3.17a.75.75 0 0 1 0 1.5H2.75A1.75 1.75 0 0 1 1 13.25V1.75C1 .784 1.784 0 2.75 0h8.5C12.216 0 13 .784 13 1.75v7.736a.75.75 0 0 1-1.5 0V1.75a.25.25 0 0 0-.25-.25h-8.5a.25.25 0 0 0-.25.25Zm13.274 9.537v-.001l-4.557 4.45a.75.75 0 0 1-1.055-.008l-1.943-1.95a.75.75 0 0 1 1.062-1.058l1.419 1.425 4.026-3.932a.75.75 0 1 1 1.048 1.074ZM4.75 4h4.5a.75.75 0 0 1 0 1.5h-4.5a.75.75 0 0 1 0-1.5ZM4 7.75A.75.75 0 0 1 4.75 7h2a.75.75 0 0 1 0 1.5h-2A.75.75 0 0 1 4 7.75Z',
		),
		'download'      => array(
			'M2.75 14A1.75 1.75 0 0 1 1 12.25v-2.5a.75.75 0 0 1 1.5 0v2.5c0 .138.112.25.25.25h10.5a.25.25 0 0 0 .25-.25v-2.5a.75.75 0 0 1 1.5 0v2.5A1.75 1.75 0 0 1 13.25 14Z',
			'M7.25 7.689V2a.75.75 0 0 1 1.5 0v5.689l1.97-1.969a.749.749 0 1 1 1.06 1.06l-3.25 3.25a.749.749 0 0 1-1.06 0L4.22 6.78a.749.749 0 1 1 1.06-1.06l1.97 1.969Z',
		),
		'sync'          => array(
			'M1.705 8.005a.75.75 0 0 1 .834.656 5.5 5.5 0 0 0 9.592 2.97l-1.204-1.204a.25.25 0 0 1 .177-.427h3.646a.25.25 0 0 1 .25.25v3.646a.25.25 0 0 1-.427.177l-1.38-1.38A7.002 7.002 0 0 1 1.05 8.84a.75.75 0 0 1 .656-.834ZM8 2.5a5.487 5.487 0 0 0-4.131 1.869l1.204 1.204A.25.25 0 0 1 4.896 6H1.25A.25.25 0 0 1 1 5.75V2.104a.25.25 0 0 1 .427-.177l1.38 1.38A7.002 7.002 0 0 1 14.95 7.16a.75.75 0 0 1-1.49.178A5.5 5.5 0 0 0 8 2.5Z',
		),
		'sliders'       => array(
			'M15 2.75a.75.75 0 0 1-.75.75h-4a.75.75 0 0 1 0-1.5h4a.75.75 0 0 1 .75.75Zm-8.5.75v1.25a.75.75 0 0 0 1.5 0v-4a.75.75 0 0 0-1.5 0V2H1.75a.75.75 0 0 0 0 1.5H6.5Zm1.25 5.25a.75.75 0 0 0 0-1.5h-6a.75.75 0 0 0 0 1.5h6ZM15 8a.75.75 0 0 1-.75.75H11.5V10a.75.75 0 1 1-1.5 0V6a.75.75 0 0 1 1.5 0v1.25h2.75A.75.75 0 0 1 15 8Zm-9 5.25v-2a.75.75 0 0 0-1.5 0v1.25H1.75a.75.75 0 0 0 0 1.5H4.5v1.25a.75.75 0 0 0 1.5 0v-2Zm9 0a.75.75 0 0 1-.75.75h-6a.75.75 0 0 1 0-1.5h6a.75.75 0 0 1 .75.75Z',
		),
		'paintbrush'    => array(
			'M11.134 1.535c.7-.509 1.416-.942 2.076-1.155.649-.21 1.463-.267 2.069.34.603.601.568 1.411.368 2.07-.202.668-.624 1.39-1.125 2.096-1.011 1.424-2.496 2.987-3.775 4.249-1.098 1.084-2.132 1.839-3.04 2.3a3.744 3.744 0 0 1-1.055 3.217c-.431.431-1.065.691-1.657.861-.614.177-1.294.287-1.914.357A21.151 21.151 0 0 1 .797 16H.743l.007-.75H.749L.742 16a.75.75 0 0 1-.743-.742l.743-.008-.742.007v-.054a21.25 21.25 0 0 1 .13-2.284c.067-.647.187-1.287.358-1.914.17-.591.43-1.226.86-1.657a3.746 3.746 0 0 1 3.227-1.054c.466-.893 1.225-1.907 2.314-2.982 1.271-1.255 2.833-2.75 4.245-3.777ZM1.62 13.089c-.051.464-.086.929-.104 1.395.466-.018.932-.053 1.396-.104a10.511 10.511 0 0 0 1.668-.309c.526-.151.856-.325 1.011-.48a2.25 2.25 0 1 0-3.182-3.182c-.155.155-.329.485-.48 1.01a10.515 10.515 0 0 0-.309 1.67Zm10.396-10.34c-1.224.89-2.605 2.189-3.822 3.384l1.718 1.718c1.21-1.205 2.51-2.597 3.387-3.833.47-.662.78-1.227.912-1.662.134-.444.032-.551.009-.575h-.001V1.78c-.014-.014-.113-.113-.548.027-.432.14-.995.462-1.655.942Zm-4.832 7.266-.001.001a9.859 9.859 0 0 0 1.63-1.142L7.155 7.216a9.7 9.7 0 0 0-1.161 1.607c.482.302.889.71 1.19 1.192Z',
		),
		'server'        => array(
			'M1.75 1h12.5c.966 0 1.75.784 1.75 1.75v4c0 .372-.116.717-.314 1 .198.283.314.628.314 1v4a1.75 1.75 0 0 1-1.75 1.75H1.75A1.75 1.75 0 0 1 0 12.75v-4c0-.358.109-.707.314-1a1.739 1.739 0 0 1-.314-1v-4C0 1.784.784 1 1.75 1ZM1.5 2.75v4c0 .138.112.25.25.25h12.5a.25.25 0 0 0 .25-.25v-4a.25.25 0 0 0-.25-.25H1.75a.25.25 0 0 0-.25.25Zm.25 5.75a.25.25 0 0 0-.25.25v4c0 .138.112.25.25.25h12.5a.25.25 0 0 0 .25-.25v-4a.25.25 0 0 0-.25-.25ZM7 4.75A.75.75 0 0 1 7.75 4h4.5a.75.75 0 0 1 0 1.5h-4.5A.75.75 0 0 1 7 4.75ZM7.75 10h4.5a.75.75 0 0 1 0 1.5h-4.5a.75.75 0 0 1 0-1.5ZM3 4.75A.75.75 0 0 1 3.75 4h.5a.75.75 0 0 1 0 1.5h-.5A.75.75 0 0 1 3 4.75ZM3.75 10h.5a.75.75 0 0 1 0 1.5h-.5a.75.75 0 0 1 0-1.5Z',
		),
		'terminal'      => array(
			'M0 2.75C0 1.784.784 1 1.75 1h12.5c.966 0 1.75.784 1.75 1.75v10.5A1.75 1.75 0 0 1 14.25 15H1.75A1.75 1.75 0 0 1 0 13.25Zm1.75-.25a.25.25 0 0 0-.25.25v10.5c0 .138.112.25.25.25h12.5a.25.25 0 0 0 .25-.25V2.75a.25.25 0 0 0-.25-.25ZM7.25 8a.749.749 0 0 1-.22.53l-2.25 2.25a.749.749 0 0 1-1.275-.326.749.749 0 0 1 .215-.734L5.44 8 3.72 6.28a.749.749 0 0 1 .326-1.275.749.749 0 0 1 .734.215l2.25 2.25c.141.14.22.331.22.53Zm1.5 1.5h3a.75.75 0 0 1 0 1.5h-3a.75.75 0 0 1 0-1.5Z',
		),
		'file-code'     => array(
			'M4 1.75C4 .784 4.784 0 5.75 0h5.586c.464 0 .909.184 1.237.513l2.914 2.914c.329.328.513.773.513 1.237v8.586A1.75 1.75 0 0 1 14.25 15h-9a.75.75 0 0 1 0-1.5h9a.25.25 0 0 0 .25-.25V6h-2.75A1.75 1.75 0 0 1 10 4.25V1.5H5.75a.25.25 0 0 0-.25.25v2.5a.75.75 0 0 1-1.5 0Zm1.72 4.97a.75.75 0 0 1 1.06 0l2 2a.75.75 0 0 1 0 1.06l-2 2a.749.749 0 0 1-1.275-.326.749.749 0 0 1 .215-.734l1.47-1.47-1.47-1.47a.75.75 0 0 1 0-1.06ZM3.28 7.78 1.81 9.25l1.47 1.47a.751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018l-2-2a.75.75 0 0 1 0-1.06l2-2a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042Zm8.22-6.218V4.25c0 .138.112.25.25.25h2.688l-.011-.013-2.914-2.914-.013-.011Z',
		),
		'book'          => array(
			'M0 1.75A.75.75 0 0 1 .75 1h4.253c1.227 0 2.317.59 3 1.501A3.743 3.743 0 0 1 11.006 1h4.245a.75.75 0 0 1 .75.75v10.5a.75.75 0 0 1-.75.75h-4.507a2.25 2.25 0 0 0-1.591.659l-.622.621a.75.75 0 0 1-1.06 0l-.622-.621A2.25 2.25 0 0 0 5.258 13H.75a.75.75 0 0 1-.75-.75Zm7.251 10.324.004-5.073-.002-2.253A2.25 2.25 0 0 0 5.003 2.5H1.5v9h3.757a3.75 3.75 0 0 1 1.994.574ZM8.755 4.75l-.004 7.322a3.752 3.752 0 0 1 1.992-.572H14.5v-9h-3.495a2.25 2.25 0 0 0-2.25 2.25Z',
		),
		'bookmark'      => array(
			'M3 2.75C3 1.784 3.784 1 4.75 1h6.5c.966 0 1.75.784 1.75 1.75v11.5a.75.75 0 0 1-1.227.579L8 11.722l-3.773 3.107A.751.751 0 0 1 3 14.25Zm1.75-.25a.25.25 0 0 0-.25.25v9.91l3.023-2.489a.75.75 0 0 1 .954 0l3.023 2.49V2.75a.25.25 0 0 0-.25-.25Z',
		),
		'home'          => array(
			'M6.906.664a1.749 1.749 0 0 1 2.187 0l5.25 4.2c.415.332.657.835.657 1.367v7.019A1.75 1.75 0 0 1 13.25 15h-3.5a.75.75 0 0 1-.75-.75V9H7v5.25a.75.75 0 0 1-.75.75h-3.5A1.75 1.75 0 0 1 1 13.25V6.23c0-.531.242-1.034.657-1.366l5.25-4.2Zm1.25 1.171a.25.25 0 0 0-.312 0l-5.25 4.2a.25.25 0 0 0-.094.196v7.019c0 .138.112.25.25.25H5.5V8.25a.75.75 0 0 1 .75-.75h3.5a.75.75 0 0 1 .75.75v5.25h2.75a.25.25 0 0 0 .25-.25V6.23a.25.25 0 0 0-.094-.195Z',
		),
		'gear'          => array(
			'M8 0a8.2 8.2 0 0 1 .701.031C9.444.095 9.99.645 10.16 1.29l.288 1.107c.018.066.079.158.212.224.231.114.454.243.668.386.123.082.233.09.299.071l1.103-.303c.644-.176 1.392.021 1.82.63.27.385.506.792.704 1.218.315.675.111 1.422-.364 1.891l-.814.806c-.049.048-.098.147-.088.294.016.257.016.515 0 .772-.01.147.038.246.088.294l.814.806c.475.469.679 1.216.364 1.891a7.977 7.977 0 0 1-.704 1.217c-.428.61-1.176.807-1.82.63l-1.102-.302c-.067-.019-.177-.011-.3.071a5.909 5.909 0 0 1-.668.386c-.133.066-.194.158-.211.224l-.29 1.106c-.168.646-.715 1.196-1.458 1.26a8.006 8.006 0 0 1-1.402 0c-.743-.064-1.289-.614-1.458-1.26l-.289-1.106c-.018-.066-.079-.158-.212-.224a5.738 5.738 0 0 1-.668-.386c-.123-.082-.233-.09-.299-.071l-1.103.303c-.644.176-1.392-.021-1.82-.63a8.12 8.12 0 0 1-.704-1.218c-.315-.675-.111-1.422.363-1.891l.815-.806c.05-.048.098-.147.088-.294a6.214 6.214 0 0 1 0-.772c.01-.147-.038-.246-.088-.294l-.815-.806C.635 6.045.431 5.298.746 4.623a7.92 7.92 0 0 1 .704-1.217c.428-.61 1.176-.807 1.82-.63l1.102.302c.067.019.177.011.3-.071.214-.143.437-.272.668-.386.133-.066.194-.158.211-.224l.29-1.106C6.009.645 6.556.095 7.299.03 7.53.01 7.764 0 8 0Zm-.571 1.525c-.036.003-.108.036-.137.146l-.289 1.105c-.147.561-.549.967-.998 1.189-.173.086-.34.183-.5.29-.417.278-.97.423-1.529.27l-1.103-.303c-.109-.03-.175.016-.195.045-.22.312-.412.644-.573.99-.014.031-.021.11.059.19l.815.806c.411.406.562.957.53 1.456a4.709 4.709 0 0 0 0 .582c.032.499-.119 1.05-.53 1.456l-.815.806c-.081.08-.073.159-.059.19.162.346.353.677.573.989.02.03.085.076.195.046l1.102-.303c.56-.153 1.113-.008 1.53.27.161.107.328.204.501.29.447.222.85.629.997 1.189l.289 1.105c.029.109.101.143.137.146a6.6 6.6 0 0 0 1.142 0c.036-.003.108-.036.137-.146l.289-1.105c.147-.561.549-.967.998-1.189.173-.086.34-.183.5-.29.417-.278.97-.423 1.529-.27l1.103.303c.109.029.175-.016.195-.045.22-.313.411-.644.573-.99.014-.031.021-.11-.059-.19l-.815-.806c-.411-.406-.562-.957-.53-1.456a4.709 4.709 0 0 0 0-.582c-.032-.499.119-1.05.53-1.456l.815-.806c.081-.08.073-.159.059-.19a6.464 6.464 0 0 0-.573-.989c-.02-.03-.085-.076-.195-.046l-1.102.303c-.56.153-1.113.008-1.53-.27a4.44 4.44 0 0 0-.501-.29c-.447-.222-.85-.629-.997-1.189l-.289-1.105c-.029-.11-.101-.143-.137-.146a6.6 6.6 0 0 0-1.142 0ZM11 8a3 3 0 1 1-6 0 3 3 0 0 1 6 0ZM9.5 8a1.5 1.5 0 1 0-3.001.001A1.5 1.5 0 0 0 9.5 8Z',
		),
		'tools'         => array(
			'M5.433 2.304A4.492 4.492 0 0 0 3.5 6c0 1.598.832 3.002 2.09 3.802.518.328.929.923.902 1.64v.008l-.164 3.337a.75.75 0 1 1-1.498-.073l.163-3.33c.002-.085-.05-.216-.207-.316A5.996 5.996 0 0 1 2 6a5.993 5.993 0 0 1 2.567-4.92 1.482 1.482 0 0 1 1.673-.04c.462.296.76.827.76 1.423v2.82c0 .082.041.16.11.206l.75.51a.25.25 0 0 0 .28 0l.75-.51A.249.249 0 0 0 9 5.282V2.463c0-.596.298-1.127.76-1.423a1.482 1.482 0 0 1 1.673.04A5.993 5.993 0 0 1 14 6a5.996 5.996 0 0 1-2.786 5.068c-.157.1-.209.23-.207.315l.163 3.33a.752.752 0 0 1-1.094.714.75.75 0 0 1-.404-.64l-.164-3.345c-.027-.717.384-1.312.902-1.64A4.495 4.495 0 0 0 12.5 6a4.492 4.492 0 0 0-1.933-3.696c-.024.017-.067.067-.067.16v2.818a1.75 1.75 0 0 1-.767 1.448l-.75.51a1.75 1.75 0 0 1-1.966 0l-.75-.51A1.75 1.75 0 0 1 5.5 5.282V2.463c0-.092-.043-.142-.067-.159Z',
		),
		'rocket'        => array(
			'M14.064 0h.186C15.216 0 16 .784 16 1.75v.186a8.752 8.752 0 0 1-2.564 6.186l-.458.459c-.314.314-.641.616-.979.904v3.207c0 .608-.315 1.172-.833 1.49l-2.774 1.707a.749.749 0 0 1-1.11-.418l-.954-3.102a1.214 1.214 0 0 1-.145-.125L3.754 9.816a1.218 1.218 0 0 1-.124-.145L.528 8.717a.749.749 0 0 1-.418-1.11l1.71-2.774A1.748 1.748 0 0 1 3.31 4h3.204c.288-.338.59-.665.904-.979l.459-.458A8.749 8.749 0 0 1 14.064 0ZM8.938 3.623h-.002l-.458.458c-.76.76-1.437 1.598-2.02 2.5l-1.5 2.317 2.143 2.143 2.317-1.5c.902-.583 1.74-1.26 2.499-2.02l.459-.458a7.25 7.25 0 0 0 2.123-5.127V1.75a.25.25 0 0 0-.25-.25h-.186a7.249 7.249 0 0 0-5.125 2.123ZM3.56 14.56c-.732.732-2.334 1.045-3.005 1.148a.234.234 0 0 1-.201-.064.234.234 0 0 1-.064-.201c.103-.671.416-2.273 1.15-3.003a1.502 1.502 0 1 1 2.12 2.12Zm6.94-3.935c-.088.06-.177.118-.266.175l-2.35 1.521.548 1.783 1.949-1.2a.25.25 0 0 0 .119-.213ZM3.678 8.116 5.2 5.766c.058-.09.117-.178.176-.266H3.309a.25.25 0 0 0-.213.119l-1.2 1.95ZM12 5a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z',
		),
		'eye'           => array(
			'M8 2c1.981 0 3.671.992 4.933 2.078 1.27 1.091 2.187 2.345 2.637 3.023a1.62 1.62 0 0 1 0 1.798c-.45.678-1.367 1.932-2.637 3.023C11.67 13.008 9.981 14 8 14c-1.981 0-3.671-.992-4.933-2.078C1.797 10.83.88 9.576.43 8.898a1.62 1.62 0 0 1 0-1.798c.45-.677 1.367-1.931 2.637-3.022C4.33 2.992 6.019 2 8 2ZM1.679 7.932a.12.12 0 0 0 0 .136c.411.622 1.241 1.75 2.366 2.717C5.176 11.758 6.527 12.5 8 12.5c1.473 0 2.825-.742 3.955-1.715 1.124-.967 1.954-2.096 2.366-2.717a.12.12 0 0 0 0-.136c-.412-.621-1.242-1.75-2.366-2.717C10.824 4.242 9.473 3.5 8 3.5c-1.473 0-2.825.742-3.955 1.715-1.124.967-1.954 2.096-2.366 2.717ZM8 10a2 2 0 1 1-.001-3.999A2 2 0 0 1 8 10Z',
		),
		'eye-off'       => array(
			'M.143 2.31a.75.75 0 0 1 1.047-.167l14.5 10.5a.75.75 0 1 1-.88 1.214l-2.248-1.628C11.346 13.19 9.792 14 8 14c-1.981 0-3.67-.992-4.933-2.078C1.797 10.832.88 9.577.43 8.9a1.619 1.619 0 0 1 0-1.797c.353-.533.995-1.42 1.868-2.305L.31 3.357A.75.75 0 0 1 .143 2.31Zm1.536 5.622A.12.12 0 0 0 1.657 8c0 .021.006.045.022.068.412.621 1.242 1.75 2.366 2.717C5.175 11.758 6.527 12.5 8 12.5c1.195 0 2.31-.488 3.29-1.191L9.063 9.695A2 2 0 0 1 6.058 7.52L3.529 5.688a14.207 14.207 0 0 0-1.85 2.244ZM8 3.5c-.516 0-1.017.09-1.499.251a.75.75 0 1 1-.473-1.423A6.207 6.207 0 0 1 8 2c1.981 0 3.67.992 4.933 2.078 1.27 1.091 2.187 2.345 2.637 3.023a1.62 1.62 0 0 1 0 1.798c-.11.166-.248.365-.41.587a.75.75 0 1 1-1.21-.887c.148-.201.272-.382.371-.53a.119.119 0 0 0 0-.137c-.412-.621-1.242-1.75-2.366-2.717C10.825 4.242 9.473 3.5 8 3.5Z',
		),
		'close'         => array(
			'M3.72 3.72a.75.75 0 0 1 1.06 0L8 6.94l3.22-3.22a.749.749 0 0 1 1.275.326.749.749 0 0 1-.215.734L9.06 8l3.22 3.22a.749.749 0 0 1-.326 1.275.749.749 0 0 1-.734-.215L8 9.06l-3.22 3.22a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042L6.94 8 3.72 4.78a.75.75 0 0 1 0-1.06Z',
		),
		'copy'          => array(
			'M0 6.75C0 5.784.784 5 1.75 5h1.5a.75.75 0 0 1 0 1.5h-1.5a.25.25 0 0 0-.25.25v7.5c0 .138.112.25.25.25h7.5a.25.25 0 0 0 .25-.25v-1.5a.75.75 0 0 1 1.5 0v1.5A1.75 1.75 0 0 1 9.25 16h-7.5A1.75 1.75 0 0 1 0 14.25Z',
			'M5 1.75C5 .784 5.784 0 6.75 0h7.5C15.216 0 16 .784 16 1.75v7.5A1.75 1.75 0 0 1 14.25 11h-7.5A1.75 1.75 0 0 1 5 9.25Zm1.75-.25a.25.25 0 0 0-.25.25v7.5c0 .138.112.25.25.25h7.5a.25.25 0 0 0 .25-.25v-7.5a.25.25 0 0 0-.25-.25Z',
		),
		'check'         => array(
			'M13.78 4.22a.75.75 0 0 1 0 1.06l-7.25 7.25a.75.75 0 0 1-1.06 0L2.22 9.28a.751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018L6 10.94l6.72-6.72a.75.75 0 0 1 1.06 0Z',
		),
		'chevron-left'  => array(
			'M9.78 12.78a.75.75 0 0 1-1.06 0L4.47 8.53a.75.75 0 0 1 0-1.06l4.25-4.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042L6.06 8l3.72 3.72a.75.75 0 0 1 0 1.06Z',
		),
		'chevron-right' => array(
			'M6.22 3.22a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042L9.94 8 6.22 4.28a.75.75 0 0 1 0-1.06Z',
		),
		'arrow-switch'  => array(
			'M5.22 14.78a.75.75 0 0 0 1.06-1.06L4.56 12h8.69a.75.75 0 0 0 0-1.5H4.56l1.72-1.72a.75.75 0 0 0-1.06-1.06l-3 3a.75.75 0 0 0 0 1.06l3 3Zm5.56-6.5a.75.75 0 1 1-1.06-1.06l1.72-1.72H2.75a.75.75 0 0 1 0-1.5h8.69L9.72 2.28a.75.75 0 0 1 1.06-1.06l3 3a.75.75 0 0 1 0 1.06l-3 3Z',
		),
		'alert'         => array(
			'M6.457 1.047c.659-1.234 2.427-1.234 3.086 0l6.082 11.378A1.75 1.75 0 0 1 14.082 15H1.918a1.75 1.75 0 0 1-1.543-2.575Zm1.763.707a.25.25 0 0 0-.44 0L1.698 13.132a.25.25 0 0 0 .22.368h12.164a.25.25 0 0 0 .22-.368Zm.53 3.996v2.5a.75.75 0 0 1-1.5 0v-2.5a.75.75 0 0 1 1.5 0ZM9 11a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z',
		),
	);

	/**
	 * Series 0100 24x24 pure filled role fallback path pairs (secondary painted before primary),
	 * optically balanced to match 16x16 Primer Octicons at 16px-22px.
	 *
	 * @var array<string, array{secondary: string, primary: string}>
	 */
	private const array ROLE_FALLBACK_24_PATHS = array(
		self::FALLBACK_PROVIDER => array(
			'secondary' => 'M4.85 8.55H7.35V13.85H4.85Z M10.40 16.90H14.75A2.60 2.60 0 0 0 17.35 14.30V10.35H19.85V14.30A5.10 5.10 0 0 1 14.75 19.40H10.40Z M2.30 5.10A3.80 3.80 0 1 1 9.90 5.10A3.80 3.80 0 1 1 2.30 5.10Z M4.70 5.10A1.40 1.40 0 1 0 7.50 5.10A1.40 1.40 0 1 0 4.70 5.10Z M14.80 7.10A3.80 3.80 0 1 1 22.40 7.10A3.80 3.80 0 1 1 14.80 7.10Z M17.20 7.10A1.40 1.40 0 1 0 20.00 7.10A1.40 1.40 0 1 0 17.20 7.10Z',
			'primary'   => 'M3.95 13.60H8.25A2.40 2.40 0 0 1 10.65 16.00V20.30A2.40 2.40 0 0 1 8.25 22.70H3.95A2.40 2.40 0 0 1 1.55 20.30V16.00A2.40 2.40 0 0 1 3.95 13.60Z',
		),
		self::FALLBACK_MIGRATOR => array(
			'secondary' => 'M4.95 10.20V6.10A4.00 4.00 0 0 1 8.95 2.10H15.05A4.00 4.00 0 0 1 19.05 6.10V7.70L20.35 6.40A1.00 1.00 0 1 1 21.77 7.82L18.76 10.83A1.00 1.00 0 0 1 17.34 10.83L14.33 7.82A1.00 1.00 0 1 1 15.75 6.40L17.05 7.70V6.10A2.00 2.00 0 0 0 15.05 4.10H8.95A2.00 2.00 0 0 0 6.95 6.10V10.20A1.00 1.00 0 0 1 4.95 10.20Z M16.00 13.00H20.10A2.40 2.40 0 0 1 22.50 15.40V19.50A2.40 2.40 0 0 1 20.10 21.90H16.00A2.40 2.40 0 0 1 13.60 19.50V15.40A2.40 2.40 0 0 1 16.00 13.00Z M16.20 15.00A0.60 0.60 0 0 0 15.60 15.60V19.30A0.60 0.60 0 0 0 16.20 19.90H19.90A0.60 0.60 0 0 0 20.50 19.30V15.60A0.60 0.60 0 0 0 19.90 15.00Z',
			'primary'   => 'M3.90 13.00H8.00A2.40 2.40 0 0 1 10.40 15.40V19.50A2.40 2.40 0 0 1 8.00 21.90H3.90A2.40 2.40 0 0 1 1.50 19.50V15.40A2.40 2.40 0 0 1 3.90 13.00Z',
		),
	);

	/**
	 * Booster-owned 24x24 stroke domain/tool glyphs optically balanced to match
	 * 16x16 Primer Octicons in live footprint and stroke weight without viewBox clipping.
	 *
	 * @var array<string, string>
	 */
	private const array CUSTOM_24_SHAPES = array(
		'blocks'           => '<rect x="2.5" y="14.3" width="7.2" height="7.2" rx="1.4" stroke-width="2"/><rect x="13.3" y="14.3" width="7.2" height="7.2" rx="1.4" stroke-width="2"/><rect x="2.5" y="3.5" width="7.2" height="7.2" rx="1.4" stroke-width="2"/><rect x="14.3" y="2.5" width="7.2" height="7.2" rx="1.4" stroke-width="2"/>',
		'site-frame'       => '<rect x="2.25" y="3.25" width="19.5" height="17.5" rx="2.2" stroke-width="2"/><line x1="2.25" y1="8.75" x2="21.75" y2="8.75" stroke-width="2"/><line x1="9.25" y1="8.75" x2="9.25" y2="20.75" stroke-width="2"/>',
		'transporter'      => '<path d="M12 2.25 3.25 7.1v9.8L12 21.75l8.75-4.85V7.1L12 2.25Z" stroke-width="2" stroke-linejoin="round"/><path d="M3.25 7.1 12 11.95l8.75-4.85M12 11.95v9.8" stroke-width="1.85" stroke-linejoin="round"/><path d="M7.65 4.7 16.35 9.5" stroke-width="1.7" stroke-linecap="round" opacity="0.7"/>',
		'blueprint-export' => '<path d="M5 12.8v5.3L12 21.8l7-3.7v-5.3" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 12.8 12 16.5l7-3.7M12 16.5v5.3" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 12.8 2 10.4 5 8.5 6.8 10" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M19 12.8 22 10.4 19 8.5 17.2 10" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M12 2.2v10m0 0-2.7-2.7M12 12.2l2.7-2.7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
		'blueprint-import' => '<path d="M5 12.8v5.3L12 21.8l7-3.7v-5.3" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 12.8 12 16.5l7-3.7M12 16.5v5.3" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 12.8 2 10.4 5 8.5 6.8 10" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M19 12.8 22 10.4 19 8.5 17.2 10" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M12 12.4V2.2m0 0L9.3 4.9M12 2.2l2.7 2.7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
		'extensions'       => '<rect x="2.5" y="2.5" width="7.6" height="7.6" rx="1.4" stroke-width="2"/><rect x="2.5" y="13.9" width="7.6" height="7.6" rx="1.4" stroke-width="2"/><rect x="13.9" y="13.9" width="7.6" height="7.6" rx="1.4" stroke-width="2"/><path d="M17.7 2.5v7.6M13.9 6.3h7.6" stroke-width="2" stroke-linecap="round"/>',
		'layers'           => '<polygon points="12,2.25 21.75,7.25 12,12.25 2.25,7.25" stroke-width="2" stroke-linejoin="round"/><path d="M2.25 12 12 17l9.75-5M2.25 16.75 12 21.75l9.75-5" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
		'compass'          => '<circle cx="12" cy="12" r="10" stroke-width="2"/><polygon points="16.4,7.6 13.6,13.6 7.6,16.4 10.4,10.4" stroke-width="1.85" stroke-linejoin="round"/>',
	);

	/**
	 * Returns decorative inline SVG markup for a locked Core glyph key, or an empty string if unknown.
	 */
	public static function markup( string $icon, string $class_name = 'ran-booster-icon', int $size = 16 ): string {
		return self::render_core_glyph( $icon, self::normalize_class_name( $class_name ), max( 1, $size ) );
	}

	/**
	 * Prints decorative inline SVG markup for a locked Core glyph key.
	 */
	public static function print( string $icon, string $class_name = 'ran-booster-icon', int $size = 16 ): void {
		echo self::markup( $icon, $class_name, $size ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes dynamic class names and path data; the remaining SVG structure is constant.
	}

	/**
	 * Builds a decorative SVG brand mark from validated ExtensionMetadata path definitions,
	 * falling back to a Core category glyph when metadata or icon_paths is absent.
	 *
	 * Renders in neutral currentColor by default; when $use_brand_color is true, applies
	 * primary_color and optional secondary_color per the 3-case WCAG 2.2 (>= 3.0:1 against
	 * #f0f0f1) color model across custom paths and Series 0100 role fallbacks.
	 */
	public static function extension_markup(
		?ExtensionMetadata $extension,
		string $fallback = self::FALLBACK_ADDON,
		string $class_name = 'ran-booster-icon',
		int $size = 16,
		bool $use_brand_color = false
	): string {
		$size    = max( 1, $size );
		$classes = self::normalize_class_name( $class_name );

		if ( null === $extension || null === $extension->icon_paths || array() === $extension->icon_paths ) {
			$fallback_key = self::has_glyph( $fallback ) ? $fallback : self::FALLBACK_ADDON;
			$primary      = $use_brand_color ? self::resolve_light_brand_color( $extension?->primary_color ) : null;

			if ( isset( self::ROLE_FALLBACK_24_PATHS[ $fallback_key ] ) ) {
				$secondary = $use_brand_color ? self::resolve_light_brand_color( $extension?->secondary_color ) : null;
				$brand     = self::brand_attributes( $classes, $primary, $secondary );

				return self::role_fallback_svg( $fallback_key, $brand['classes'], $size, $brand['style'], null !== $secondary );
			}

			$brand = self::brand_attributes( $classes, $primary );

			return self::render_core_glyph( $fallback_key, $brand['classes'], $size, $brand['style'] );
		}

		$is_two_tone = self::has_secondary_tone( $extension );
		$primary     = $use_brand_color ? self::resolve_light_brand_color( $extension->primary_color ) : null;
		$secondary   = $use_brand_color && $is_two_tone ? self::resolve_light_brand_color( $extension->secondary_color ) : null;
		$brand       = self::brand_attributes( $classes, $primary, $secondary );

		$paths = '';
		foreach ( $extension->icon_paths as $entry ) {
			if ( is_string( $entry ) ) {
				$paths .= '<path d="' . esc_attr( $entry ) . '"></path>';
				continue;
			}

			$tone_class = null !== $secondary && 'secondary' === ( $entry['tone'] ?? null )
				? ' class="ran-booster-icon__secondary"'
				: '';
			$fill_rule  = isset( $entry['fill_rule'] ) ? ' fill-rule="' . esc_attr( $entry['fill_rule'] ) . '"' : '';
			$paths     .= '<path' . $tone_class . ' d="' . esc_attr( $entry['d'] ) . '"' . $fill_rule . '></path>';
		}

		return '<svg class="' . esc_attr( $brand['classes'] ) . '"' . $brand['style'] . ' xmlns="http://www.w3.org/2000/svg" viewBox="' . esc_attr( $extension->icon_view_box ) . '" width="' . $size . '" height="' . $size . '" fill="currentColor" aria-hidden="true" focusable="false">' . $paths . '</svg>';
	}

	/**
	 * Prints a decorative SVG brand mark from ExtensionMetadata or its Core category fallback.
	 */
	public static function print_extension(
		?ExtensionMetadata $extension,
		string $fallback = self::FALLBACK_ADDON,
		string $class_name = 'ran-booster-icon',
		int $size = 16,
		bool $use_brand_color = false
	): void {
		echo self::extension_markup( $extension, $fallback, $class_name, $size, $use_brand_color ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- extension_markup() escapes all emitted SVG attributes.
	}

	/**
	 * Returns a Git provider brand mark from ExtensionMetadata, falling back to git-host.
	 */
	public static function provider_markup(
		?ExtensionMetadata $extension = null,
		string $class_name = 'ran-booster-icon',
		int $size = 16,
		bool $use_brand_color = false
	): string {
		return self::extension_markup( $extension, self::FALLBACK_PROVIDER, $class_name, $size, $use_brand_color );
	}

	/**
	 * Prints a Git provider brand mark or the git-host fallback.
	 */
	public static function print_provider(
		?ExtensionMetadata $extension = null,
		string $class_name = 'ran-booster-icon',
		int $size = 16,
		bool $use_brand_color = false
	): void {
		echo self::provider_markup( $extension, $class_name, $size, $use_brand_color ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- provider_markup() escapes all emitted SVG attributes.
	}

	/**
	 * Returns the framed entity identity mark (48x48 desktop, 40x40 on narrow viewports).
	 *
	 * Pass a Core glyph key for fixed entities (repo, blocks, site-frame, transporter) or
	 * ExtensionMetadata|null for extension-backed entities (defaulting to git-host, or pass
	 * FALLBACK_ADDON / FALLBACK_MIGRATOR for non-provider extensions).
	 */
	public static function identity_mark(
		string|ExtensionMetadata|null $subject,
		string $class_name = '',
		bool $use_brand_color = false,
		string $fallback = self::FALLBACK_PROVIDER
	): string {
		$classes = 'ran-booster-identity-mark';
		$style   = '';

		if ( is_string( $subject ) ) {
			$primary = self::markup( $subject, 'ran-booster-identity-mark__glyph', 22 );
			if ( '' === $primary ) {
				return '';
			}
		} else {
			$fallback_key = self::has_glyph( $fallback ) ? $fallback : self::FALLBACK_ADDON;
			$tinted       = self::tinted_identity_colors( $subject, $fallback_key, $use_brand_color );
			if ( null !== $tinted ) {
				$classes .= ' ran-booster-identity-mark--tinted';
				$style    = ' style="--ran-booster-identity-mark-bg: ' . esc_attr( $tinted['bg'] ) . '; --ran-booster-identity-mark-color: ' . esc_attr( $tinted['color'] ) . ';"';
				$primary  = self::extension_markup( $subject, $fallback_key, 'ran-booster-identity-mark__glyph', 22, false );
			} else {
				$primary = self::extension_markup( $subject, $fallback_key, 'ran-booster-identity-mark__glyph', 22, $use_brand_color );
			}
		}

		$extra = trim( $class_name );
		if ( '' !== $extra ) {
			$classes .= ' ' . $extra;
		}

		return '<span class="' . esc_attr( $classes ) . '"' . $style . ' aria-hidden="true">' . $primary . '</span>';
	}

	/**
	 * Prints the framed entity identity mark (48x48 desktop, 40x40 on narrow viewports).
	 */
	public static function print_identity_mark(
		string|ExtensionMetadata|null $subject,
		string $class_name = '',
		bool $use_brand_color = false,
		string $fallback = self::FALLBACK_PROVIDER
	): void {
		echo self::identity_mark( $subject, $class_name, $use_brand_color, $fallback ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- identity_mark() escapes class names and delegates SVG construction to markup()/extension_markup().
	}

	/**
	 * Returns the Series 0100 128x128 no-artwork fallback tile on a Parchment (#f2efe5) field
	 * with a centered 64x64 Core category glyph, a 30px full-bleed hatched footer band, and a
	 * subtle inset edge, tinted from contrast-verified extension colors (defaulting to #10364e).
	 *
	 * Never renders third-party ExtensionMetadata::$icon_paths at 128x128.
	 */
	public static function extension_tile_markup(
		?ExtensionMetadata $extension,
		string $class_name = 'ran-booster-extension-tile',
		string $fallback = self::FALLBACK_ADDON
	): string {
		$primary_color = $extension?->primary_color;
		$accent        = null !== $primary_color && self::contrast_ratio( $primary_color, self::TILE_FIELD_HEX ) >= self::MIN_NON_TEXT_CONTRAST
			? $primary_color
			: self::EXTENSION_TILE_FALLBACK_HEX;
		$trimmed       = trim( $class_name );
		$classes       = '' === $trimmed
			? 'ran-booster-extension-tile'
			: ( str_contains( ' ' . $trimmed . ' ', ' ran-booster-extension-tile ' ) ? $trimmed : $trimmed . ' ran-booster-extension-tile' );

		if ( isset( self::ROLE_FALLBACK_24_PATHS[ $fallback ] ) ) {
			$secondary_color = $extension?->secondary_color;
			$secondary_fill  = null !== $secondary_color && self::contrast_ratio( $secondary_color, self::TILE_FIELD_HEX ) >= self::MIN_NON_TEXT_CONTRAST
				? $secondary_color
				: $accent;
			$pair            = self::ROLE_FALLBACK_24_PATHS[ $fallback ];
			$glyph           = '<g class="ran-booster-extension-tile__mark ran-booster-extension-tile__mark--filled" transform="translate(32 16) scale(2.6667)">'
				. '<path fill="' . esc_attr( $secondary_fill ) . '" d="' . esc_attr( $pair['secondary'] ) . '"/>'
				. '<path fill="' . esc_attr( $accent ) . '" d="' . esc_attr( $pair['primary'] ) . '"/>'
				. '</g>';
		} else {
			$stroke_shape = self::CUSTOM_24_SHAPES[ $fallback ] ?? self::CUSTOM_24_SHAPES[ self::FALLBACK_ADDON ];
			$glyph        = '<g class="ran-booster-extension-tile__mark ran-booster-extension-tile__mark--stroke" transform="translate(32 16) scale(2.6667)" fill="none" stroke="' . esc_attr( $accent ) . '">'
				. $stroke_shape
				. '</g>';
		}

		return '<svg class="' . esc_attr( $classes ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128" width="128" height="128" aria-hidden="true" focusable="false">'
			. '<rect class="ran-booster-extension-tile__field" width="128" height="128" fill="' . self::TILE_FIELD_HEX . '"/>'
			. $glyph
			. '<rect class="ran-booster-extension-tile__band" x="0" y="98" width="128" height="30" fill="' . esc_attr( $accent ) . '"/>'
			. '<g class="ran-booster-extension-tile__hatch" transform="translate(29 108)" fill="none" stroke="' . self::TILE_FIELD_HEX . '" stroke-width="1.4" stroke-opacity="0.72">'
			. '<path d="' . self::TILE_HATCH_PATH . '"/>'
			. '</g>'
			. '<rect class="ran-booster-extension-tile__edge" x="0.5" y="0.5" width="127" height="127" fill="none" stroke="' . self::EXTENSION_TILE_FALLBACK_HEX . '" stroke-opacity="0.16"/>'
			. '</svg>';
	}

	/**
	 * Prints the Series 0100 128x128 no-artwork extension fallback tile markup.
	 */
	public static function print_extension_tile(
		?ExtensionMetadata $extension,
		string $class_name = 'ran-booster-extension-tile',
		string $fallback = self::FALLBACK_ADDON
	): void {
		echo self::extension_tile_markup( $extension, $class_name, $fallback ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- extension_tile_markup() escapes dynamic classes, colors, and path data; the remaining SVG structure is constant.
	}

	/**
	 * Prints one per-page <template> containing keyed eye, eye-off, and close icons
	 * for cloning by vanilla JS toggles and Popover close buttons.
	 */
	public static function print_toggle_template(): void {
		$icons = '';
		foreach ( self::TOGGLE_ICONS as $icon ) {
			$icons .= self::filled_svg( $icon, ' data-ran-booster-admin-icon="' . $icon . '"', 'ran-booster-icon', 16 );
		}

		echo '<template id="' . esc_attr( self::TEMPLATE_ID ) . '">' . $icons . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- filled_svg() escapes path data; toggle icon keys and wrapper attributes are constant.
	}

	/**
	 * Returns the canonical Core glyph key for a recorded Activity or deployment operation,
	 * or an empty string when the operation has no mapped icon.
	 */
	public static function for_operation( string $operation, ?string $fallback_source = null ): string {
		$icon = match ( trim( $operation ) ) {
			'webhook.push',
			'webhook.delivery',
			'webhook.upsert',
			'webhook.check',
			'webhook.ping',
			'webhook.remove',
			'webhook.deploy'      => 'broadcast',
			'branch.check',
			'branch.deploy',
			'package.switch_to_branch' => 'git-branch',
			'release.check',
			'package.install',
			'package.switch'           => 'tag',
			'install',
			'update',
			'package.update',
			'deploy'              => 'sync',
			'package.adopt'       => 'layers',
			'blueprint.export'    => 'blueprint-export',
			'blueprint.apply'     => 'blueprint-import',
			'credential.validate',
			'credential.delete'   => 'key',
			'storage.provision',
			'storage.adopt',
			'storage.reset',
			'storage.confirm_origin' => 'lock',
			'diagnostics.run'     => 'pulse',
			'workflow.assessment' => 'checklist',
			'addon.report'        => 'extensions',
			default               => '',
		};

		if ( '' !== $icon || null === $fallback_source ) {
			return $icon;
		}

		return 'webhook' === $fallback_source ? 'broadcast' : 'sync';
	}

	/**
	 * Returns the WCAG 2.2 relative-luminance contrast ratio between two strict 6-digit hex colors,
	 * or 0.0 when either input is not a valid #rrggbb color.
	 */
	public static function contrast_ratio( string $color_a, string $color_b ): float {
		$lum_a = self::relative_luminance( $color_a );
		$lum_b = self::relative_luminance( $color_b );
		if ( null === $lum_a || null === $lum_b ) {
			return 0.0;
		}

		return ( max( $lum_a, $lum_b ) + 0.05 ) / ( min( $lum_a, $lum_b ) + 0.05 );
	}

	/**
	 * Checks whether a strict 6-digit hex color achieves >= 3:1 WCAG non-text contrast against
	 * WordPress's #f0f0f1 admin canvas (and therefore also against lighter #ffffff surfaces).
	 */
	public static function meets_light_surface_contrast( string $hex_color ): bool {
		return self::contrast_ratio( $hex_color, self::CANVAS_HEX ) >= self::MIN_NON_TEXT_CONTRAST;
	}

	private static function relative_luminance( string $hex_color ): ?float {
		if ( 1 !== preg_match( '/\A#([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})\z/D', $hex_color, $matches ) ) {
			return null;
		}

		return ( 0.2126 * self::linearize_channel( (int) hexdec( $matches[1] ) ) )
			+ ( 0.7152 * self::linearize_channel( (int) hexdec( $matches[2] ) ) )
			+ ( 0.0722 * self::linearize_channel( (int) hexdec( $matches[3] ) ) );
	}

	private static function linearize_channel( int $channel ): float {
		$normalized = $channel / 255.0;

		return $normalized <= 0.04045
			? $normalized / 12.92
			: ( ( $normalized + 0.055 ) / 1.055 ) ** 2.4;
	}

	private static function resolve_light_brand_color( ?string $color ): ?string {
		return null !== $color && self::meets_light_surface_contrast( $color ) ? $color : null;
	}

	private static function has_secondary_tone( ExtensionMetadata $extension ): bool {
		if ( null === $extension->icon_paths ) {
			return false;
		}

		foreach ( $extension->icon_paths as $entry ) {
			if ( is_array( $entry ) && 'secondary' === ( $entry['tone'] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array{bg: string, color: string}|null
	 */
	private static function tinted_identity_colors( ?ExtensionMetadata $extension, string $fallback_icon, bool $use_brand_color ): ?array {
		if ( ! $use_brand_color || null === $extension || null === $extension->primary_color || null === $extension->secondary_color ) {
			return null;
		}

		if ( self::contrast_ratio( $extension->primary_color, $extension->secondary_color ) < self::MIN_NON_TEXT_CONTRAST ) {
			return null;
		}

		if ( null !== $extension->icon_paths && array() !== $extension->icon_paths ) {
			$allow_tint = ! self::has_secondary_tone( $extension );
		} elseif ( isset( self::ROLE_FALLBACK_24_PATHS[ $fallback_icon ] ) ) {
			$allow_tint = ! self::meets_light_surface_contrast( $extension->secondary_color );
		} else {
			$allow_tint = true;
		}

		if ( ! $allow_tint ) {
			return null;
		}

		return array(
			'bg'    => $extension->secondary_color,
			'color' => $extension->primary_color,
		);
	}

	/**
	 * @return array{classes: string, style: string}
	 */
	private static function brand_attributes( string $classes, ?string $primary_color, ?string $secondary_color = null ): array {
		$declarations = array();
		if ( null !== $primary_color ) {
			$declarations[] = '--ran-booster-icon-brand-color: ' . esc_attr( $primary_color ) . ';';
		}
		if ( null !== $secondary_color ) {
			$declarations[] = '--ran-booster-icon-secondary-color: ' . esc_attr( $secondary_color ) . ';';
		}
		if ( array() === $declarations ) {
			return array(
				'classes' => $classes,
				'style'   => '',
			);
		}

		return array(
			'classes' => $classes . ' ran-booster-icon--branded',
			'style'   => ' style="' . implode( ' ', $declarations ) . '"',
		);
	}

	private static function has_glyph( string $icon ): bool {
		return isset( self::FILLED_16_PATHS[ $icon ] )
			|| isset( self::ROLE_FALLBACK_24_PATHS[ $icon ] )
			|| isset( self::CUSTOM_24_SHAPES[ $icon ] );
	}

	private static function render_core_glyph( string $icon, string $classes, int $size, string $style = '' ): string {
		if ( isset( self::FILLED_16_PATHS[ $icon ] ) ) {
			return self::filled_svg( $icon, '', $classes, $size, $style );
		}

		if ( isset( self::ROLE_FALLBACK_24_PATHS[ $icon ] ) ) {
			return self::role_fallback_svg( $icon, $classes, $size, $style, false );
		}

		if ( isset( self::CUSTOM_24_SHAPES[ $icon ] ) ) {
			return '<svg class="' . esc_attr( $classes ) . '"' . $style . ' xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" aria-hidden="true" focusable="false">' . self::CUSTOM_24_SHAPES[ $icon ] . '</svg>';
		}

		return '';
	}

	private static function role_fallback_svg( string $icon, string $classes, int $size, string $style, bool $two_tone ): string {
		$pair            = self::ROLE_FALLBACK_24_PATHS[ $icon ];
		$secondary_class = $two_tone ? ' class="ran-booster-icon__secondary"' : '';

		return '<svg class="' . esc_attr( $classes ) . '"' . $style . ' xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="currentColor" aria-hidden="true" focusable="false">'
			. '<path' . $secondary_class . ' d="' . esc_attr( $pair['secondary'] ) . '"></path>'
			. '<path d="' . esc_attr( $pair['primary'] ) . '"></path>'
			. '</svg>';
	}

	private static function normalize_class_name( string $class_name ): string {
		$trimmed = trim( $class_name );
		if ( '' === $trimmed ) {
			return 'ran-booster-icon';
		}

		$tokens = preg_split( '/\s+/', $trimmed );
		if ( ! is_array( $tokens ) ) {
			return 'ran-booster-icon';
		}

		return in_array( 'ran-booster-icon', $tokens, true )
			? implode( ' ', $tokens )
			: 'ran-booster-icon ' . implode( ' ', $tokens );
	}

	private static function filled_svg( string $icon, string $attributes, string $class_name, int $size, string $style = '' ): string {
		if ( ! isset( self::FILLED_16_PATHS[ $icon ] ) ) {
			return '';
		}

		$paths = '';
		foreach ( self::FILLED_16_PATHS[ $icon ] as $path_data ) {
			$paths .= '<path d="' . esc_attr( $path_data ) . '"></path>';
		}

		return '<svg' . $attributes . ' class="' . esc_attr( $class_name ) . '"' . $style . ' xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="' . $size . '" height="' . $size . '" fill="currentColor" aria-hidden="true" focusable="false">' . $paths . '</svg>';
	}
}
