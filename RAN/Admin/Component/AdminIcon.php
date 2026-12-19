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
 * - 10 Booster-owned 24x24 stroke domain/tool glyphs,
 * - 30 crisp 16x16 filled marks (monochrome Git diamond + Primer Octicons),
 * - validated path-list SVG construction from RAN\Extension\ExtensionMetadata
 *   (never accepting raw SVG XML), with automatic category fallbacks,
 * - the 40x40 single-icon entity identity mark, and
 * - one per-page <template> for JS-toggled eye/eye-off and close chrome icons.
 */
final class AdminIcon {

	public const string TEMPLATE_ID = 'ran-booster-admin-icons';

	public const string FALLBACK_PROVIDER = 'git-host';
	public const string FALLBACK_MIGRATOR = 'migrator';
	public const string FALLBACK_ADDON    = 'extensions';

	private const float MIN_NON_TEXT_CONTRAST        = 3.0;
	private const float CANVAS_RELATIVE_LUMINANCE    = 0.871963150;
	private const string EXTENSION_TILE_FALLBACK_HEX = '#10364e';

	/**
	 * Icon keys emitted in the per-page toggle template for JS-managed controls.
	 *
	 * @var list<string>
	 */
	public const array TOGGLE_ICONS = array( 'eye', 'eye-off', 'close' );

	/**
	 * 16x16 filled vector glyphs: monochrome Git diamond (repo) and Primer Octicons.
	 *
	 * @var array<string, list<string>>
	 */
	private const array FILLED_16_PATHS = array(
		'repo'          => array(
			'M15.698 7.287L8.712.302a1.03 1.03 0 0 0-1.457 0l-1.45 1.45l1.84 1.84a1.223 1.223 0 0 1 1.55 1.56l1.773 1.774a1.224 1.224 0 0 1 1.267 2.025a1.226 1.226 0 0 1-2.001-1.334L8.579 5.963v4.353q.177.085.324.231a1.226 1.226 0 1 1-1.332-.267V5.887a1.226 1.226 0 0 1-.666-1.608L5.093 2.465l-4.79 4.79a1.03 1.03 0 0 0 0 1.457l6.986 6.986a1.03 1.03 0 0 0 1.457 0l6.953-6.953a1.03 1.03 0 0 0 0-1.458',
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
	);

	/**
	 * Booster-owned 24x24 stroke domain/tool glyphs.
	 *
	 * @var array<string, string>
	 */
	private const array CUSTOM_24_SHAPES = array(
		'blocks'           => '<rect x="3.5" y="13.5" width="7" height="7" rx="1.2" stroke-width="1.8"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.2" stroke-width="1.8"/><rect x="3.5" y="3.5" width="7" height="7" rx="1.2" stroke-width="1.8"/><rect x="14.5" y="2.5" width="7" height="7" rx="1.2" stroke-width="1.8"/>',
		'site-frame'       => '<rect x="3" y="4" width="18" height="16" rx="2" stroke-width="1.8"/><line x1="3" y1="9" x2="21" y2="9" stroke-width="1.8"/><line x1="9.5" y1="9" x2="9.5" y2="20" stroke-width="1.8"/>',
		'git-host'         => '<circle cx="12" cy="12" r="8.5" stroke-width="1.75"/><ellipse cx="12" cy="12" rx="3.8" ry="8.5" stroke-width="1.5"/><path d="M4 9.2h16M4 14.8h16" stroke-width="1.5"/>',
		'migrator'         => '<rect x="3" y="14" width="6.5" height="6.5" rx="1.4" stroke-width="1.6" stroke-dasharray="2.4 2"/><rect x="14.5" y="14" width="6.5" height="6.5" rx="1.4" stroke-width="1.8"/><path d="M6.25 11 V7.5 A2.75 2.75 0 0 1 9 4.75 H15 A2.75 2.75 0 0 1 17.75 7.5 V11" stroke-width="1.75" stroke-linecap="round"/><path d="M15 8.2 L17.75 11 L20.5 8.2" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
		'transporter'      => '<path d="M12 3 4.5 7.2v9.6L12 21l7.5-4.2V7.2L12 3Z" stroke-width="1.75" stroke-linejoin="round"/><path d="M4.5 7.2 12 11.4l7.5-4.2M12 11.4V21" stroke-width="1.6" stroke-linejoin="round"/><path d="m8.25 5.1 7.5 4.2" stroke-width="1.5" stroke-linecap="round" opacity="0.65"/>',
		'blueprint-export' => '<path d="M5.5 13v5.2L12 21.8l6.5-3.6V13" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/><path d="M5.5 13 12 16.5 18.5 13M12 16.5v5.3" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M5.5 13 2.3 10.6 5.2 8.7 6.8 10.1" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M18.5 13 21.7 10.6 18.8 8.7 17.2 10.1" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M12 2.6v9.6m0 0L9.5 9.7M12 12.2l2.5-2.5" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
		'blueprint-import' => '<path d="M5.5 13v5.2L12 21.8l6.5-3.6V13" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/><path d="M5.5 13 12 16.5 18.5 13M12 16.5v5.3" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M5.5 13 2.3 10.6 5.2 8.7 6.8 10.1" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M18.5 13 21.7 10.6 18.8 8.7 17.2 10.1" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M12 12.6V2.6m0 0L9.4 5.2M12 2.6l2.6 2.6" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
		'extensions'       => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.3" stroke-width="1.8"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.3" stroke-width="1.8"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.3" stroke-width="1.8"/><path d="M17 3.5v7M13.5 7h7" stroke-width="1.8" stroke-linecap="round"/>',
		'layers'           => '<polygon points="12,3.5 20.5,8 12,12.5 3.5,8" stroke-width="1.75" stroke-linejoin="round"/><path d="m3.5 12 8.5 4.5L20.5 12M3.5 16l8.5 4.5L20.5 16" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
		'compass'          => '<circle cx="12" cy="12" r="9" stroke-width="1.75"/><polygon points="15.8,8.2 13.4,13.4 8.2,15.8 10.6,10.6" stroke-width="1.65" stroke-linejoin="round"/>',
	);

	/**
	 * Returns all canonical Core glyph keys supported by markup() and print().
	 *
	 * @return list<string>
	 */
	public static function glyph_keys(): array {
		return array_merge( array_keys( self::CUSTOM_24_SHAPES ), array_keys( self::FILLED_16_PATHS ) );
	}

	/**
	 * Returns decorative inline SVG markup for a locked Core glyph key, or an empty string if unknown.
	 */
	public static function markup( string $icon, string $class_name = 'ran-booster-icon', int $size = 16 ): string {
		$size    = max( 1, $size );
		$classes = self::normalize_class_name( $class_name );

		if ( isset( self::FILLED_16_PATHS[ $icon ] ) ) {
			return self::filled_svg( $icon, '', $classes, $size );
		}

		if ( isset( self::CUSTOM_24_SHAPES[ $icon ] ) ) {
			return '<svg class="' . esc_attr( $classes ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" aria-hidden="true" focusable="false">' . self::CUSTOM_24_SHAPES[ $icon ] . '</svg>';
		}

		return '';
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
	 * Renders in neutral currentColor by default; applies primary_color only when requested
	 * and verified to hold >= 3:1 WCAG non-text contrast against WordPress's #f0f0f1 canvas
	 * (which also guarantees >= 3:1 against lighter #ffffff card/tile surfaces).
	 */
	public static function extension_markup(
		?ExtensionMetadata $extension,
		string $fallback = self::FALLBACK_ADDON,
		string $class_name = 'ran-booster-icon',
		int $size = 16,
		bool $use_brand_color = false
	): string {
		if ( null === $extension || null === $extension->icon_paths || array() === $extension->icon_paths ) {
			$fallback_key = self::has_glyph( $fallback ) ? $fallback : self::FALLBACK_ADDON;

			return self::markup( $fallback_key, $class_name, $size );
		}

		$paths = '';
		foreach ( $extension->icon_paths as $entry ) {
			if ( is_string( $entry ) ) {
				$paths .= '<path d="' . esc_attr( $entry ) . '"></path>';
				continue;
			}

			$fill_rule = isset( $entry['fill_rule'] ) ? ' fill-rule="' . esc_attr( $entry['fill_rule'] ) . '"' : '';
			$paths    .= '<path d="' . esc_attr( $entry['d'] ) . '"' . $fill_rule . '></path>';
		}

		$size        = max( 1, $size );
		$classes     = self::normalize_class_name( $class_name );
		$brand_style = '';
		if ( $use_brand_color && null !== $extension->primary_color && self::meets_light_surface_contrast( $extension->primary_color ) ) {
			$classes    .= ' ran-booster-icon--branded';
			$brand_style = ' style="--ran-booster-icon-brand-color: ' . esc_attr( $extension->primary_color ) . ';"';
		}

		return '<svg class="' . esc_attr( $classes ) . '"' . $brand_style . ' xmlns="http://www.w3.org/2000/svg" viewBox="' . esc_attr( $extension->icon_view_box ) . '" width="' . $size . '" height="' . $size . '" fill="currentColor" aria-hidden="true" focusable="false">' . $paths . '</svg>';
	}

	/**
	 * Prints an extension brand mark or its Core category fallback.
	 */
	public static function print_extension(
		?ExtensionMetadata $extension,
		string $fallback = self::FALLBACK_ADDON,
		string $class_name = 'ran-booster-icon',
		int $size = 16,
		bool $use_brand_color = false
	): void {
		echo self::extension_markup( $extension, $fallback, $class_name, $size, $use_brand_color ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- extension_markup() escapes every attribute and builds paths strictly from validated ExtensionMetadata.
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
	 * Returns the framed 40x40 entity identity mark.
	 *
	 * Pass a Core glyph key for fixed entities (repo, blocks, site-frame, transporter) or
	 * ExtensionMetadata|null for provider-backed entities (falling back to git-host).
	 */
	public static function identity_mark(
		string|ExtensionMetadata|null $subject,
		string $class_name = '',
		bool $use_brand_color = false
	): string {
		if ( is_string( $subject ) ) {
			$primary = self::markup( $subject, 'ran-booster-identity-mark__glyph', 22 );
			if ( '' === $primary ) {
				return '';
			}
		} else {
			$primary = self::provider_markup( $subject, 'ran-booster-identity-mark__glyph', 22, $use_brand_color );
		}

		$classes = 'ran-booster-identity-mark';
		$extra   = trim( $class_name );
		if ( '' !== $extra ) {
			$classes .= ' ' . $extra;
		}

		return '<span class="' . esc_attr( $classes ) . '" aria-hidden="true">' . $primary . '</span>';
	}

	/**
	 * Prints the framed 40x40 entity identity mark.
	 */
	public static function print_identity_mark(
		string|ExtensionMetadata|null $subject,
		string $class_name = '',
		bool $use_brand_color = false
	): void {
		echo self::identity_mark( $subject, $class_name, $use_brand_color ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- identity_mark() escapes class names and delegates SVG construction to markup()/provider_markup().
	}

	/**
	 * Returns the RAN-owned 128x128 Git-diamond + concentric-ring tile for an active
	 * extension, tinted from ExtensionMetadata::$primary_color after WCAG >= 3:1
	 * non-text contrast verification (falling back to Booster Navy #10364e).
	 *
	 * Never renders third-party ExtensionMetadata::$icon_paths at 128x128.
	 */
	public static function extension_tile_markup(
		?ExtensionMetadata $extension,
		string $class_name = 'ran-booster-extension-tile'
	): string {
		$primary_color = $extension?->primary_color;
		$accent        = null !== $primary_color && self::meets_light_surface_contrast( $primary_color )
			? $primary_color
			: self::EXTENSION_TILE_FALLBACK_HEX;
		$trimmed       = trim( $class_name );
		$classes       = '' === $trimmed
			? 'ran-booster-extension-tile'
			: ( str_contains( ' ' . $trimmed . ' ', ' ran-booster-extension-tile ' ) ? $trimmed : $trimmed . ' ran-booster-extension-tile' );
		$diamond_path  = self::FILLED_16_PATHS['repo'][0];

		return '<svg class="' . esc_attr( $classes ) . '" style="--ran-ext-accent: ' . esc_attr( $accent ) . ';" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128" width="128" height="128" aria-hidden="true" focusable="false">'
			. '<g class="ran-booster-extension-tile__rings" fill="none" stroke-opacity="0.12">'
			. '<circle cx="64" cy="64" r="54" stroke-width="1.6"/>'
			. '<circle cx="66.6" cy="61.4" r="42.6" stroke-width="1.3"/>'
			. '<circle cx="69.2" cy="58.8" r="31.3" stroke-width="1.1"/>'
			. '<circle cx="71.8" cy="56.2" r="20.5" stroke-width="0.9"/>'
			. '</g>'
			. '<g class="ran-booster-extension-tile__mark" transform="translate(36 36) scale(3.5)">'
			. '<path d="' . esc_attr( $diamond_path ) . '"/>'
			. '</g>'
			. '</svg>';
	}

	/**
	 * Prints the RAN-owned 128x128 extension tile markup.
	 */
	public static function print_extension_tile(
		?ExtensionMetadata $extension,
		string $class_name = 'ran-booster-extension-tile'
	): void {
		echo self::extension_tile_markup( $extension, $class_name ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- extension_tile_markup() escapes dynamic classes, accent, and path data; the remaining SVG structure is constant.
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
			'storage.reset'       => 'lock',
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
	 * Checks whether a strict 6-digit hex color achieves >= 3:1 WCAG non-text contrast against
	 * WordPress's #f0f0f1 admin canvas (and therefore also against lighter #ffffff surfaces).
	 */
	public static function meets_light_surface_contrast( string $hex_color ): bool {
		if ( 1 !== preg_match( '/\A#([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})\z/D', $hex_color, $matches ) ) {
			return false;
		}

		$luminance = ( 0.2126 * self::linearize_channel( (int) hexdec( $matches[1] ) ) )
			+ ( 0.7152 * self::linearize_channel( (int) hexdec( $matches[2] ) ) )
			+ ( 0.0722 * self::linearize_channel( (int) hexdec( $matches[3] ) ) );

		return ( ( self::CANVAS_RELATIVE_LUMINANCE + 0.05 ) / ( $luminance + 0.05 ) ) >= self::MIN_NON_TEXT_CONTRAST;
	}

	private static function linearize_channel( int $channel ): float {
		$normalized = $channel / 255.0;

		return $normalized <= 0.04045
			? $normalized / 12.92
			: ( ( $normalized + 0.055 ) / 1.055 ) ** 2.4;
	}

	private static function has_glyph( string $icon ): bool {
		return isset( self::FILLED_16_PATHS[ $icon ] ) || isset( self::CUSTOM_24_SHAPES[ $icon ] );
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

	private static function filled_svg( string $icon, string $attributes, string $class_name, int $size ): string {
		if ( ! isset( self::FILLED_16_PATHS[ $icon ] ) ) {
			return '';
		}

		$paths = '';
		foreach ( self::FILLED_16_PATHS[ $icon ] as $path_data ) {
			$paths .= '<path d="' . esc_attr( $path_data ) . '"></path>';
		}

		return '<svg' . $attributes . ' class="' . esc_attr( $class_name ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="' . $size . '" height="' . $size . '" fill="currentColor" aria-hidden="true" focusable="false">' . $paths . '</svg>';
	}
}
