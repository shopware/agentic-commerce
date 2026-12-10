// Product-export template, kept as a JS module rather than an imported `.twig` file.
// See header.xml.twig.js for why.

export default `{%- set title = product.translated.name|default(product.name)|default('')|trim -%}
{%- set description = product.translated.description|default('')|replace({'&nbsp;': ' ', '<br>': ' ', '<br/>': ' ', '<br />': ' ', '</p>': ' ', '</li>': ' ', '</div>': ' '})|striptags|trim -%}
{%- set description = description|default(title) -%}
{%- set price = product.calculatedPrice -%}
{%- if product.calculatedPrices.count > 0 -%}
    {%- set price = product.calculatedPrices.first -%}
{%- endif -%}
{%- set unitPrice = price.unitPrice -%}
{%- set regularPriceValue = unitPrice -%}
{%- set salePriceValue = null -%}
{%- if price.listPrice is defined and price.listPrice and price.listPrice.price > unitPrice -%}
    {%- set regularPriceValue = price.listPrice.price -%}
    {%- set salePriceValue = unitPrice -%}
{%- endif -%}
{%- set imageUrl = '' -%}
{%- if product.cover is defined and product.cover and product.cover.media is defined and product.cover.media -%}
    {%- set imageUrl = product.cover.media.url -%}
{%- endif -%}
{%- set additionalImageUrls = [] -%}
{%- if product.media is defined and product.media -%}
    {%- for productMedia in product.media -%}
        {%- if productMedia.media is defined and productMedia.media and productMedia.media.url and productMedia.id != product.coverId -%}
            {%- set isVideo = productMedia.media.mediaType is defined and productMedia.media.mediaType and productMedia.media.mediaType.name == 'VIDEO' -%}
            {%- if not isVideo -%}
                {%- set additionalImageUrls = additionalImageUrls|merge([productMedia.media.url]) -%}
            {%- endif -%}
        {%- endif -%}
    {%- endfor -%}
{%- endif -%}
{%- set hasVariantListing = productExport.includeVariants and (product.parentId or product.childCount > 0) -%}
{#- @deprecated tag:v2.0.0 - remove 3rd argument 'productId' once min. required Shopware version >= 6.7.14 -#}
{%- set productUrl = entitySeoUrl('product', product.id, 'productId') ~ '?referringSalesChannel=' ~ provider.referringSalesChannel -%}
{%- if provider.affiliateCode -%}
    {%- set productUrl = productUrl ~ '&affiliateCode=' ~ provider.affiliateCode|url_encode -%}
{%- endif -%}
{%- if provider.campaignCode -%}
    {%- set productUrl = productUrl ~ '&campaignCode=' ~ provider.campaignCode|url_encode -%}
{%- endif -%}

{%- set itemId = product.productNumber ? product.productNumber : product.id -%}
{%- set availability = product.available ? 'in stock' : 'out of stock' -%}
{%- set brand = '' -%}
{%- if product.manufacturer is defined and product.manufacturer -%}
    {%- set brand = product.manufacturer.translated.name|default('')|trim -%}
{%- endif -%}
{%- set gtin = product.ean|default('')|trim -%}
{%- if gtin and not (gtin matches '/^([0-9]{8}|[0-9]{12,14})$/') -%}
    {%- set gtin = '' -%}
{%- endif -%}
{%- set mpn = product.manufacturerNumber|default('')|trim -%}
{%- set categoryPath = '' -%}
{%- if product.categories is defined and product.categories and product.categories.count > 0 -%}
    {%- set categoryPath = product.categories.first.getBreadCrumb|slice(1)|join(' > ') -%}
{%- endif -%}

{%- set mappedVariantOptions = {} -%}
{%- set customVariantEntries = [] -%}
{%- set reservedCustomGroupIds = [] -%}
{%- if provider.variantMapping is defined and provider.variantMapping -%}
    {%- for mappingProperty, propertyGroupIds in provider.variantMapping -%}
        {%- if mappingProperty != 'custom_variants' and propertyGroupIds -%}
            {%- for propertyGroupId in propertyGroupIds -%}
                {%- if propertyGroupId and propertyGroupId not in reservedCustomGroupIds -%}
                    {%- set reservedCustomGroupIds = reservedCustomGroupIds|merge([propertyGroupId]) -%}
                {%- endif -%}
            {%- endfor -%}
        {%- endif -%}
    {%- endfor -%}
{%- endif -%}
{%- if provider.variantMapping is defined and provider.variantMapping -%}
    {%- for mappingProperty, propertyGroupIds in provider.variantMapping -%}
        {%- if propertyGroupIds -%}
            {%- if mappingProperty == 'custom_variants' -%}
                {%- for customPropertyGroupId in propertyGroupIds -%}
                    {%- if customVariantEntries|length < 3 and customPropertyGroupId not in reservedCustomGroupIds -%}
                        {%- set customOptionName = null -%}
                        {%- set customCategoryName = null -%}

                        {%- if product.options is defined and product.options -%}
                            {%- for option in product.options -%}
                                {%- if customOptionName is null and option.groupId and option.groupId == customPropertyGroupId -%}
                                    {%- set optionName = option.translated.name|default(option.name)|default('') -%}
                                    {%- if optionName -%}
                                        {%- set customOptionName = optionName -%}
                                    {%- endif -%}

                                    {%- if option.group is defined and option.group -%}
                                        {%- set groupName = option.group.translated.name|default(option.group.name)|default('') -%}
                                        {%- if groupName -%}
                                            {%- set customCategoryName = groupName -%}
                                        {%- endif -%}
                                    {%- endif -%}
                                {%- endif -%}
                            {%- endfor -%}
                        {%- endif -%}

                        {%- if (customOptionName is null or customCategoryName is null) and product.sortedProperties is defined and product.sortedProperties -%}
                            {%- for group in product.sortedProperties -%}
                                {%- if group.id and group.id == customPropertyGroupId -%}
                                    {%- if customCategoryName is null -%}
                                        {%- set groupName = group.translated.name|default(group.name)|default('') -%}
                                        {%- if groupName -%}
                                            {%- set customCategoryName = groupName -%}
                                        {%- endif -%}
                                    {%- endif -%}

                                    {%- if customOptionName is null and group.options is defined and group.options -%}
                                        {%- for option in group.options -%}
                                            {%- if customOptionName is null -%}
                                                {%- set optionName = option.translated.name|default(option.name)|default('') -%}
                                                {%- if optionName -%}
                                                    {%- set customOptionName = optionName -%}
                                                {%- endif -%}
                                            {%- endif -%}
                                        {%- endfor -%}
                                    {%- endif -%}
                                {%- endif -%}
                            {%- endfor -%}
                        {%- endif -%}

                        {%- if customCategoryName and customOptionName -%}
                            {%- set customVariantEntries = customVariantEntries|merge([{
                                'category': customCategoryName,
                                'option': customOptionName
                            }]) -%}
                        {%- endif -%}
                    {%- endif -%}
                {%- endfor -%}
            {%- else -%}
                {%- set variantPropertyOptionName = null -%}

                {%- if product.options is defined and product.options -%}
                    {%- for option in product.options -%}
                        {%- if variantPropertyOptionName is null and option.groupId and option.groupId in propertyGroupIds -%}
                            {%- set optionName = option.translated.name|default(option.name)|default('') -%}
                            {%- if optionName -%}
                                {%- set variantPropertyOptionName = optionName -%}
                            {%- endif -%}
                        {%- endif -%}
                    {%- endfor -%}
                {%- endif -%}

                {%- if variantPropertyOptionName is null and product.sortedProperties is defined and product.sortedProperties -%}
                    {%- for group in product.sortedProperties -%}
                        {%- if variantPropertyOptionName is null and group.id and group.id in propertyGroupIds and group.options is defined and group.options -%}
                            {%- for option in group.options -%}
                                {%- if variantPropertyOptionName is null -%}
                                    {%- set optionName = option.translated.name|default(option.name)|default('') -%}
                                    {%- if optionName -%}
                                        {%- set variantPropertyOptionName = optionName -%}
                                    {%- endif -%}
                                {%- endif -%}
                            {%- endfor -%}
                        {%- endif -%}
                    {%- endfor -%}
                {%- endif -%}

                {%- if variantPropertyOptionName is not null -%}
                    {%- set mappedVariantOptions = mappedVariantOptions|merge({
                        (mappingProperty): variantPropertyOptionName
                    }) -%}
                {%- endif -%}
            {%- endif -%}
        {%- endif -%}
    {%- endfor -%}
{%- endif -%}

{%- set condition = 'new' -%}
{%- if mappedVariantOptions.condition is defined and mappedVariantOptions.condition -%}
    {%- set condition = mappedVariantOptions.condition|lower|trim|preg_replace('/[[:space:]_-]+/', '_') -%}
    {%- if condition not in ['new', 'refurbished', 'used', 'used_like_new', 'used_good', 'used_fair', 'cpo', 'open_box_new'] -%}
        {%- set condition = '' -%}
    {%- endif -%}
{%- endif -%}
{%- set gender = (mappedVariantOptions.gender is defined ? mappedVariantOptions.gender : '')|lower|trim -%}
{%- if gender not in ['female', 'male', 'unisex'] -%}
    {%- set gender = '' -%}
{%- endif -%}
{%- set ageGroup = (mappedVariantOptions.age_group is defined ? mappedVariantOptions.age_group : '')|lower|trim -%}
{%- if ageGroup not in ['adult', 'all ages', 'teen', 'kids', 'toddler', 'infant', 'newborn'] -%}
    {%- set ageGroup = '' -%}
{%- endif -%}

{# Skip rows Meta rejects anyway; a skipped row is removed from a scheduled replace feed. #}
{%- if title and imageUrl -%}
<item>
    <g:id>{{ itemId|escape }}</g:id>
    <g:title>{{ title|slice(0, 200)|escape }}</g:title>
    <g:description>{{ description|slice(0, 9999)|escape }}</g:description>
    <g:link>{{ productUrl|escape }}</g:link>
    <g:image_link>{{ imageUrl|escape }}</g:image_link>
    {%- for additionalImageUrl in additionalImageUrls|slice(0, 10) %}
    <additional_image_link>{{ additionalImageUrl|escape }}</additional_image_link>
    {%- endfor %}
    <g:availability>{{ availability }}</g:availability>
    {%- if condition %}
    <g:condition>{{ condition|escape }}</g:condition>
    {%- endif %}
    <g:price>{{ regularPriceValue|number_format(context.currency.itemRounding.decimals, '.', '') }} {{ context.currency.isoCode }}</g:price>
    {%- if salePriceValue is not null %}
    <g:sale_price>{{ salePriceValue|number_format(context.currency.itemRounding.decimals, '.', '') }} {{ context.currency.isoCode }}</g:sale_price>
    {%- endif %}
    {%- if brand %}
    <g:brand>{{ brand|slice(0, 100)|escape }}</g:brand>
    {%- endif %}
    {%- if gtin %}
    <g:gtin>{{ gtin|escape }}</g:gtin>
    {%- endif %}
    {%- if mpn %}
    <g:mpn>{{ mpn|slice(0, 100)|escape }}</g:mpn>
    {%- endif %}
    {%- if not gtin and not mpn and not brand %}
    <g:identifier_exists>no</g:identifier_exists>
    {%- endif %}
    {%- if categoryPath %}
    <g:product_type>{{ categoryPath|slice(0, 1000)|escape }}</g:product_type>
    {%- endif %}
    {%- if hasVariantListing %}
    <g:item_group_id>{{ (product.parentId ? product.parentId : product.id)|escape }}</g:item_group_id>
    {%- endif %}
    {%- if mappedVariantOptions.color is defined and mappedVariantOptions.color %}
    <g:color>{{ mappedVariantOptions.color|slice(0, 200)|escape }}</g:color>
    {%- endif %}
    {%- if mappedVariantOptions.size is defined and mappedVariantOptions.size %}
    <g:size>{{ mappedVariantOptions.size|slice(0, 200)|escape }}</g:size>
    {%- endif %}
    {%- if gender %}
    <g:gender>{{ gender|escape }}</g:gender>
    {%- endif %}
    {%- if ageGroup %}
    <g:age_group>{{ ageGroup|escape }}</g:age_group>
    {%- endif %}
    {%- if mappedVariantOptions.material is defined and mappedVariantOptions.material %}
    <g:material>{{ mappedVariantOptions.material|slice(0, 200)|escape }}</g:material>
    {%- endif %}
    {%- if mappedVariantOptions.pattern is defined and mappedVariantOptions.pattern %}
    <g:pattern>{{ mappedVariantOptions.pattern|slice(0, 100)|escape }}</g:pattern>
    {%- endif %}
    {%- for customEntry in customVariantEntries %}
    <additional_variant_attribute>
        <label>{{ customEntry.category|escape }}</label>
        <value>{{ customEntry.option|escape }}</value>
    </additional_variant_attribute>
    {%- endfor %}
    {%- set measurements = agentic_product_measurements(product) %}
    {%- if measurements.weight %}
    <g:shipping_weight>{{ measurements.weight.display|escape }}</g:shipping_weight>
    {%- endif %}
</item>
{%- endif -%}
`;
