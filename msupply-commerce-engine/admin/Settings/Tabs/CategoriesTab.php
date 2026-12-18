<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Categories\CategoryRules;
use MSCE\Categories\CategorySync;

defined( 'ABSPATH' ) || exit;

/**
 * Category settings.
 *
 * Categories are no longer created as WooCommerce terms. This tab keeps the
 * keyword rules, the fallback category and the naming option; they decide which
 * categories a part belongs to when the catalogue category tables are built
 * from msce_parts.
 */
final class CategoriesTab extends AbstractTab {

    public function slug() { return 'categories'; }
    public function label() { return __( 'Categories', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_categories'; }

    public function defaults() {
        return CategorySync::default_settings();
    }

    public function sanitize( array $input ) {
        // Normalize the rules textarea: parse → re-format so saved storage is
        // canonical even if the admin's input was sloppy.
        $rules_raw    = isset( $input['rules'] ) ? (string) $input['rules'] : '';
        $parsed_rules = CategoryRules::parse_textarea( $rules_raw );
        $rules_clean  = CategoryRules::format_textarea( $parsed_rules );

        return [
            'title_case'        => empty( $input['title_case'] )        ? 0 : 1,
            'enable_classifier' => empty( $input['enable_classifier'] ) ? 0 : 1,
            'enable_fallback'   => empty( $input['enable_fallback'] )   ? 0 : 1,
            'fallback_parent'   => sanitize_text_field( $input['fallback_parent'] ?? 'Parts' ) ?: 'Parts',
            'fallback_child'    => sanitize_text_field( $input['fallback_child'] ?? 'Uncategorized Parts' ),
            'rules'             => $rules_clean,
            'max_categories'    => max( 1, min( 10, (int) ( $input['max_categories'] ?? 3 ) ) ),
        ];
    }

    public function render( array $values ) {
        $distinct_pairs = CategorySync::count_distinct_pairs();
        ?>
        <h2><?php esc_html_e( 'Category settings', 'msupply-commerce-engine' ); ?></h2>
        <p class="description"><?php esc_html_e( 'Categories are built from the price file (msce_parts) and the keyword rules below. They are no longer created as WooCommerce category terms.', 'msupply-commerce-engine' ); ?></p>
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Normalize case', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[title_case]" value="1" <?php checked( $values['title_case'], 1 ); ?>>
                        <?php esc_html_e( 'Title-case category names (e.g. "LAUNDRY", "laundry" → "Laundry"). Leave off to preserve acronyms like "GE" or "HVAC".', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e( 'Classifier (keyword → category mapping)', 'msupply-commerce-engine' ); ?></h2>
        <p class="description"><?php esc_html_e( 'When the supplier file leaves CATEGORY/SUBCATEGORY blank, the classifier scans each product\'s DESCRIPTION, NAME, and MAKE for a keyword that matches one of the rules below. Rules are checked in order, so put more-specific rules first.', 'msupply-commerce-engine' ); ?></p>
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Enable keyword classifier', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[enable_classifier]" value="1" <?php checked( $values['enable_classifier'], 1 ); ?>>
                        <?php esc_html_e( 'Match product descriptions against the rules below to assign categories when the supplier didn\'t.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-cat-max"><?php esc_html_e( 'Categories per product', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-cat-max" type="number" min="1" max="10" name="msce[max_categories]" value="<?php echo esc_attr( $values['max_categories'] ); ?>">
                    <p class="description"><?php esc_html_e( 'A product can match several keyword rules and then belongs to up to this many categories (rule order decides which come first). 1 = only the first matching rule. A category given in the price file always stands alone.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-cat-rules"><?php esc_html_e( 'Rules', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <?php
                    $rules_display = $values['rules'] !== ''
                        ? $values['rules']
                        : CategoryRules::format_textarea( CategoryRules::DEFAULT_RULES );
                    ?>
                    <textarea id="msce-cat-rules" name="msce[rules]" rows="14" class="large-text code"
                              placeholder="dishwasher, dish washer => Appliances &gt; Dishwashers"><?php echo esc_textarea( $rules_display ); ?></textarea>
                    <p class="description">
                        <?php esc_html_e( 'One rule per line in the form `keyword, keyword, ... => Parent > Child`. Comments start with `#`. Lines without `=>` are ignored. Empty input falls back to the built-in defaults.', 'msupply-commerce-engine' ); ?>
                        <br>
                        <?php
                        $rule_count    = count( CategoryRules::all() );
                        $default_count = count( CategoryRules::DEFAULT_RULES );
                        printf(
                            /* translators: 1: active rule count, 2: default rule count */
                            esc_html__( 'Currently %1$d active rule(s) (%2$d built-in + custom).', 'msupply-commerce-engine' ),
                            (int) $rule_count,
                            (int) $default_count
                        );
                        ?>
                    </p>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e( 'Fallback', 'msupply-commerce-engine' ); ?></h2>
        <p class="description"><?php esc_html_e( 'When neither the supplier data nor any keyword rule matches, the product gets assigned to this fallback path so it\'s never orphaned.', 'msupply-commerce-engine' ); ?></p>
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Enable fallback', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[enable_fallback]" value="1" <?php checked( $values['enable_fallback'], 1 ); ?>>
                        <?php esc_html_e( 'Assign the fallback path when no other tier matches.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-fb-parent"><?php esc_html_e( 'Fallback parent category', 'msupply-commerce-engine' ); ?></label></th>
                <td><input id="msce-fb-parent" type="text" class="regular-text" name="msce[fallback_parent]" value="<?php echo esc_attr( $values['fallback_parent'] ); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-fb-child"><?php esc_html_e( 'Fallback subcategory', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-fb-child" type="text" class="regular-text" name="msce[fallback_child]" value="<?php echo esc_attr( $values['fallback_child'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Leave blank to assign only the parent category.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
        </table>

        <p class="description">
            <?php printf(
                /* translators: %s: distinct pairs in msce_parts. */
                esc_html__( 'Status: %s distinct (category, subcategory) pairs in msce_parts.', 'msupply-commerce-engine' ),
                '<strong>' . esc_html( number_format_i18n( $distinct_pairs ) ) . '</strong>'
            ); ?>
        </p>
        <?php
    }
}
