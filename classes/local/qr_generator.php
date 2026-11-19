<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * TriView Proctor (quizaccess_triview)
 *
 * @package     quizaccess_triview
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_triview\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Generates local SVG QR codes without external API calls or third-party Composer dependencies.
 */
class qr_generator {
    /**
     * Generates a clean inline HTML5-safe SVG QR code for the given payload.
     *
     * @param string $payload URL or text to encode.
     * @param int $modulesize Pixel size per QR module.
     * @param string $color Foreground fill color.
     * @return string Inline SVG markup starting with <svg ...>.
     */
    public static function generate_svg(string $payload, int $modulesize = 5, string $color = '#0f172a'): string {
        $rawsvg = self::render_core_svg($payload, $modulesize, $color);

        // Strip XML prolog and DOCTYPE for direct HTML5/Mustache embedding.
        $svg = preg_replace('/<\?xml[^>]*\?>\s*/i', '', $rawsvg);
        $svg = preg_replace('/<!DOCTYPE[^>]*>\s*/i', '', (string) $svg);
        $svg = trim((string) $svg);

        // Ensure responsive scaling via viewBox and add a crisp white background for dark-mode themes.
        if (preg_match('/<svg\b([^>]*)>/i', $svg, $matches)) {
            $attrs = $matches[1];
            $width = 0;
            $height = 0;
            if (preg_match('/\bwidth="([^"]+)"/i', $attrs, $wmatch)) {
                $width = (float) $wmatch[1];
            }
            if (preg_match('/\bheight="([^"]+)"/i', $attrs, $hmatch)) {
                $height = (float) $hmatch[1];
            }
            $extraattrs = '';
            if (stripos($attrs, 'viewBox=') === false && $width > 0 && $height > 0) {
                $extraattrs .= ' viewBox="0 0 ' . $width . ' ' . $height . '"';
            }
            if (stripos($attrs, 'class=') === false) {
                $extraattrs .= ' class="quizaccess-triview-qr-svg"';
            }
            $alt = s(get_string('preflight_qr_alt', 'quizaccess_triview'));
            $extraattrs .= ' role="img" aria-label="' . $alt . '"';

            $replacement = '<svg' . $attrs . $extraattrs . '>' . "\n" .
                "\t" . '<rect width="100%" height="100%" fill="#ffffff" />';
            $svg = preg_replace('/<svg\b[^>]*>/i', $replacement, $svg, 1);
        }

        return (string) $svg;
    }

    /**
     * Generates a base64 SVG data URI for standalone image rendering.
     *
     * @param string $payload URL or text to encode.
     * @param int $modulesize Pixel size per QR module.
     * @param string $color Foreground fill color.
     * @return string Data URI string (data:image/svg+xml;base64,...).
     */
    public static function generate_data_uri(string $payload, int $modulesize = 5, string $color = '#000000'): string {
        $rawsvg = self::render_core_svg($payload, $modulesize, $color);
        return 'data:image/svg+xml;base64,' . base64_encode($rawsvg);
    }

    /**
     * Invokes Moodle's native core_qrcode wrapper over TCPDF2DBarcode.
     *
     * @param string $payload URL or text to encode.
     * @param int $modulesize Pixel size per QR module.
     * @param string $color Foreground fill color.
     * @return string Raw SVG document produced by TCPDF.
     */
    protected static function render_core_svg(string $payload, int $modulesize, string $color): string {
        $size = max(2, $modulesize);
        $qrcode = new \core_qrcode($payload);
        return (string) $qrcode->getBarcodeSVGcode($size, $size, $color);
    }
}
