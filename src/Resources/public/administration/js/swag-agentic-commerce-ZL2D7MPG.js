(()=>{var b=(e,t,i)=>()=>{if(i)throw i[0];try{return e&&(t=e(e=0)),t}catch(a){throw i=[a],a}};var V,Ae=b(()=>{({Criteria:V}=Shopware.Data);Shopware.Mixin.register("export-channel-filter",{inject:["repositoryFactory","filterFactory"],data(){return{exportChannelOptions:[]}},computed:{salesChannelRepository(){return this.repositoryFactory.create("sales_channel")}},methods:{loadExportChannelOptions(){let e=new V(1,500);e.addFilter(V.equals("typeId",Shopware.Defaults.agenticCommerceTypeId)),e.addSorting(V.sort("name")),this.salesChannelRepository.search(e).then(t=>{this.exportChannelOptions=t})},insertExportChannelFilter(e,t,i,a){let n=this.filterFactory.create(t,{"export-channel-filter":{property:"salesChannelTracking.salesChannelId",type:"multi-select-filter",label:this.$t(i),placeholder:this.$t(a),valueProperty:"id",labelProperty:"name",options:this.exportChannelOptions}}).pop(),s=e.findIndex(r=>r.name==="campaign-code-filter");return s!==-1?e.splice(s+1,0,n):e.push(n),e}}})});var yt,ke=b(()=>{({Component:yt}=Shopware);yt.override("sw-order-list",{mixins:[Shopware.Mixin.getByName("export-channel-filter")],computed:{orderCriteria(){let e=this.$super("orderCriteria");return e.addAssociation("salesChannelTracking.salesChannel"),e},listFilters(){let e=this.$super("listFilters");return this.insertExportChannelFilter(e,"order","sw-export-channel-tracking.general.exportChannelLabel","sw-export-channel-tracking.general.exportChannelFilterPlaceholder")}},methods:{createdComponent(){return this.defaultFilters.push("export-channel-filter"),this.loadExportChannelOptions(),this.$super("createdComponent")},getOrderColumns(){let e=this.$super("getOrderColumns");return e.push({property:"extensions.salesChannelTracking.salesChannel.name",dataIndex:"extensions.salesChannelTracking.salesChannelId",label:"sw-export-channel-tracking.general.exportChannelLabel",allowResize:!0,visible:!1}),e}}})});var bt,Pe=b(()=>{({Component:bt}=Shopware);bt.override("sw-customer-list",{mixins:[Shopware.Mixin.getByName("export-channel-filter")],computed:{defaultCriteria(){let e=this.$super("defaultCriteria");return e.addAssociation("salesChannelTracking.salesChannel"),e},listFilters(){let e=this.$super("listFilters");return this.insertExportChannelFilter(e,"customer","sw-export-channel-tracking.general.exportChannelLabel","sw-export-channel-tracking.general.exportChannelFilterPlaceholder")}},methods:{createdComponent(){return this.defaultFilters.push("export-channel-filter"),this.loadExportChannelOptions(),this.$super("createdComponent")},getCustomerColumns(){let e=this.$super("getCustomerColumns");return e.push({property:"extensions.salesChannelTracking.salesChannel.name",dataIndex:"extensions.salesChannelTracking.salesChannelId",label:"sw-export-channel-tracking.general.exportChannelLabel",allowResize:!0,visible:!1}),e}}})});var xt={};var Te=b(()=>{Ae();ke();Pe();Shopware.Module.register("sw-export-channel-tracking",{type:"core",name:"export-channel-tracking",title:"sw-export-channel-tracking.general.mainMenuItemGeneral",description:"sw-export-channel-tracking.general.descriptionTextModule"})});var Ee="sw-sales-channel-detail-agentic-commerce-integration",m=!!Shopware?.Component?.getComponentRegistry?.().has(Ee);Shopware.Defaults.agenticCommerceTypeId||(Shopware.Defaults.agenticCommerceTypeId="5e29f9890c4d4d519a1c7f9d5c24b7c1");var Ie=Shopware.Classes.ApiService,{Application:L}=Shopware,E=class extends Ie{constructor(t,i,a="ucp"){super(t,i,a)}getSalesChannels(){return this.httpClient.get("/_admin/ucp/sales-channels",this.options())}getSalesChannel(t){return this.httpClient.get(this.basePath(t),this.options())}getConfig(t){return this.httpClient.get(this.basePath(t,"/config"),this.options())}saveConfig(t,i){return this.httpClient.put(this.basePath(t,"/config"),i,this.options())}getProfilePreview(t){return this.httpClient.get(this.basePath(t,"/profile-preview"),this.options())}previewConfig(t,i){return this.httpClient.post(this.basePath(t,"/profile-preview"),i,this.options())}basePath(t,i=""){return`/_admin/ucp/sales-channels/${encodeURIComponent(t)}${i}`}options(){return{headers:this.getBasicHeaders()}}};L.addServiceProvider("ucpAdminApiService",()=>{let e=L.getContainer("init");return new E(e.httpClient,Shopware.Service("loginService"))});Shopware.Service("privileges").addPrivilegeMappingEntry({category:"permissions",parent:null,key:"customer",roles:{viewer:{privileges:["sales_channel_tracking_customer:read"],dependencies:[]}}});Shopware.Service("privileges").addPrivilegeMappingEntry({category:"permissions",parent:null,key:"sales_channel",roles:{viewer:{privileges:["system_config:read","sales_channel_tracking_order:read","sales_channel_tracking_customer:read","order:read","order_transaction:read","state_machine_state:read"],dependencies:[]},editor:{privileges:["system_config:update","system_config:create","system_config:delete","property_group:read"],dependencies:[]},creator:{privileges:["property_group:read"],dependencies:[]}}});Shopware.Service("privileges").addPrivilegeMappingEntry({category:"permissions",parent:null,key:"ucp",roles:{viewer:{privileges:["system_config:read","sales_channel:read","sales_channel_domain:read"],dependencies:[]},editor:{privileges:["system_config:update"],dependencies:["ucp.viewer"]},key_rotator:{privileges:[],dependencies:["ucp.viewer"]}}});var F=`{% set title = product.translated.name|default(product.name)|default('')|trim %}
{% set description = product.translated.description|default(title)|default('')|striptags|trim %}
{% set price = product.calculatedPrice %}
{% if product.calculatedPrices.count > 0 %}
    {% set price = product.calculatedPrices.last %}
{% endif %}
{% set unitPrice = price.unitPrice %}
{% set regularPriceValue = unitPrice %}
{% set salePriceValue = null %}
{% if price.listPrice is defined and price.listPrice %}
    {% set regularPriceValue = price.listPrice.price %}
    {% if price.listPrice.price > unitPrice %}
        {% set salePriceValue = unitPrice %}
    {% endif %}
{% endif %}
{% set imageUrl = '' %}
{% if product.cover is defined and product.cover and product.cover.media is defined and product.cover.media %}
    {% set imageUrl = product.cover.media.url %}
{% endif %}
{% set additionalImageUrls = [] %}
{% if product.media is defined and product.media %}
    {% for productMedia in product.media %}
        {% if productMedia.media is defined and productMedia.media and productMedia.media.url and productMedia.id != product.coverId %}
            {% set additionalImageUrls = additionalImageUrls|merge([productMedia.media.url]) %}
        {% endif %}
    {% endfor %}
{% endif %}
{% set hasVariants = product.parentId or product.childCount > 0 %}
{% set isConcreteVariant = product.parentId %}
{#- @deprecated tag:v2.0.0 - remove 3rd argument 'productId' once min. required Shopware version >= 6.7.14 -#}
{% set productUrl = entitySeoUrl('product', product.id, 'productId') ~ '?referringSalesChannel=' ~ provider.referringSalesChannel %}
{% if provider.affiliateCode %}
    {% set productUrl = productUrl ~ '&affiliateCode=' ~ provider.affiliateCode|url_encode %}
{% endif %}
{% if provider.campaignCode %}
    {% set productUrl = productUrl ~ '&campaignCode=' ~ provider.campaignCode|url_encode %}
{% endif %}
{% set feedRow = {
    'is_eligible_search': provider.isEligibleSearch,
    'is_eligible_checkout': provider.isEligibleCheckout,
    'item_id': product.productNumber ? product.productNumber : product.id,
    'title': title,
    'description': description,
    'url': productUrl,
    'image_url': imageUrl,
    'price': (regularPriceValue|number_format(context.currency.itemRounding.decimals, '.', '')) ~ ' ' ~ context.currency.isoCode,
    'availability': product.available ? 'in_stock' : (product.restockTime ? 'backorder' : 'out_of_stock'),
    'brand': (product.manufacturer is defined and product.manufacturer) ? product.manufacturer.translated.name : provider.sellerName,
    'seller_name': provider.sellerName,
    'seller_url': provider.sellerUrl,
    'return_policy': provider.returnPolicyUrl,
    'store_country': provider.storeCountry,
    'gtin': product.ean|default(''),
    'mpn': product.manufacturerNumber|default(''),
    'is_digital': product.downloads is defined and product.downloads|length > 0
} %}
{% if provider.targetCountries is not empty %}
    {% set feedRow = feedRow|merge({
        'target_countries': provider.targetCountries
    }) %}
{% endif %}
{% if additionalImageUrls is not empty %}
    {% set feedRow = feedRow|merge({
        'additional_image_urls': additionalImageUrls|join(',')
    }) %}
{% endif %}
{% if salePriceValue is not null %}
    {% set feedRow = feedRow|merge({
        'sale_price': (salePriceValue|number_format(context.currency.itemRounding.decimals, '.', '')) ~ ' ' ~ context.currency.isoCode
    }) %}
{% endif %}
{% set feedRow = feedRow|merge({
    'listing_has_variations': hasVariants
}) %}
{% if hasVariants %}
    {% set offerId = 'SKU-' ~ (product.productNumber ? product.productNumber : product.id) ~ '-' ~ (regularPriceValue|number_format(context.currency.itemRounding.decimals, '.', '')) %}
    {% set feedRow = feedRow|merge({
        'offer_id': offerId,
        'group_id': product.parentId ? product.parentId : product.id,
        'item_group_title': title
    }) %}

    {% if isConcreteVariant %}
        {# Collect resolved variant output fields and the final OpenAI variant_dict payload #}
        {% set mappedVariantOptions = {} %}
        {% set variantDict = {} %}
        {% set customVariantEntries = [] %}

        {# Property groups used by specific mappings (color/size/...) are excluded from custom variants #}
        {% set reservedCustomGroupIds = [] %}
        {% if provider.variantMapping is defined and provider.variantMapping %}
            {% for mappingProperty, propertyGroupIds in provider.variantMapping %}
                {% if mappingProperty != 'custom_variants' and propertyGroupIds %}
                    {% for propertyGroupId in propertyGroupIds %}
                        {% if propertyGroupId and propertyGroupId not in reservedCustomGroupIds %}
                            {% set reservedCustomGroupIds = reservedCustomGroupIds|merge([propertyGroupId]) %}
                        {% endif %}
                    {% endfor %}
                {% endif %}
            {% endfor %}
        {% endif %}
        {% if provider.variantMapping is defined and provider.variantMapping %}
            {% for mappingProperty, propertyGroupIds in provider.variantMapping %}
                {% if propertyGroupIds %}
                    {% if mappingProperty == 'custom_variants' %}
                        {# Resolve up to 3 custom variant entries: category (group name) + option (selected value) #}
                        {% for customPropertyGroupId in propertyGroupIds %}
                            {% if customVariantEntries|length < 3 and customPropertyGroupId not in reservedCustomGroupIds %}
                                {% set customOptionName = null %}
                                {% set customCategoryName = null %}

                                {# Try to resolve custom category and option from direct product options first #}
                                {% if product.options is defined and product.options %}
                                    {% for option in product.options %}
                                        {% if customOptionName is null and option.groupId and option.groupId == customPropertyGroupId %}
                                            {% set optionName = option.translated.name|default(option.name)|default('') %}
                                            {% if optionName %}
                                                {% set customOptionName = optionName %}
                                            {% endif %}

                                            {% if option.group is defined and option.group %}
                                                {% set groupName = option.group.translated.name|default(option.group.name)|default('') %}
                                                {% if groupName %}
                                                    {% set customCategoryName = groupName %}
                                                {% endif %}
                                            {% endif %}
                                        {% endif %}
                                    {% endfor %}
                                {% endif %}

                                {# Fallback to sortedProperties when category or option is still missing #}
                                {% if (customOptionName is null or customCategoryName is null) and product.sortedProperties is defined and product.sortedProperties %}
                                    {% for group in product.sortedProperties %}
                                        {% if group.id and group.id == customPropertyGroupId %}
                                            {% if customCategoryName is null %}
                                                {% set groupName = group.translated.name|default(group.name)|default('') %}
                                                {% if groupName %}
                                                    {% set customCategoryName = groupName %}
                                                {% endif %}
                                            {% endif %}

                                            {# Pick the first option value from the matched custom property group #}
                                            {% if customOptionName is null and group.options is defined and group.options %}
                                                {% for option in group.options %}
                                                    {% if customOptionName is null %}
                                                        {% set optionName = option.translated.name|default(option.name)|default('') %}
                                                        {% if optionName %}
                                                            {% set customOptionName = optionName %}
                                                        {% endif %}
                                                    {% endif %}
                                                {% endfor %}
                                            {% endif %}
                                        {% endif %}
                                    {% endfor %}
                                {% endif %}

                                {# Add custom variant entry when both category and option were resolved #}
                                {% if customCategoryName and customOptionName %}
                                    {% set customVariantEntries = customVariantEntries|merge([{
                                        'category': customCategoryName,
                                        'option': customOptionName
                                    }]) %}
                                {% endif %}
                            {% endif %}
                        {% endfor %}
                    {% else %}
                        {# Resolve standard mappings (color/size/size_system/gender/material): first matching option wins #}
                        {% set variantPropertyOptionName = null %}

                        {# Check direct variant options on the product first #}
                        {% if product.options is defined and product.options %}
                            {% for option in product.options %}
                                {% if variantPropertyOptionName is null and option.groupId and option.groupId in propertyGroupIds %}
                                    {% set optionName = option.translated.name|default(option.name)|default('') %}
                                    {% if optionName %}
                                        {% set variantPropertyOptionName = optionName %}
                                    {% endif %}
                                {% endif %}
                            {% endfor %}
                        {% endif %}

                        {# Fallback to sortedProperties when no direct option matches #}
                        {% if variantPropertyOptionName is null and product.sortedProperties is defined and product.sortedProperties %}
                            {% for group in product.sortedProperties %}
                                {% if variantPropertyOptionName is null and group.id and group.id in propertyGroupIds and group.options is defined and group.options %}
                                    {% for option in group.options %}
                                        {% if variantPropertyOptionName is null %}
                                            {% set optionName = option.translated.name|default(option.name)|default('') %}
                                            {% if optionName %}
                                                {% set variantPropertyOptionName = optionName %}
                                            {% endif %}
                                        {% endif %}
                                    {% endfor %}
                                {% endif %}
                            {% endfor %}
                        {% endif %}

                        {# Add resolved standard variant value for the mapped OpenAI field #}
                        {% if variantPropertyOptionName is not null %}
                            {% set mappedVariantOptions = mappedVariantOptions|merge({
                                (mappingProperty): variantPropertyOptionName
                            }) %}
                        {% endif %}
                    {% endif %}
                {% endif %}
            {% endfor %}
        {% endif %}

        {% if mappedVariantOptions is not empty %}
            {# Standard mapped fields are emitted as top-level fields and mirrored into variant_dict #}
            {% for variantKey, variantValue in mappedVariantOptions %}
                {% if variantValue %}
                    {% set variantDict = variantDict|merge({
                        (variantKey): variantValue
                    }) %}
                {% endif %}
            {% endfor %}
            {% set feedRow = feedRow|merge(mappedVariantOptions) %}
        {% endif %}

        {% if customVariantEntries is not empty %}
            {# Emit custom variants as custom_variant1..3_(category|option) and mirror into variant_dict #}
            {% for customEntry in customVariantEntries %}
                {% set customIndex = loop.index %}
                {% if customIndex <= 3 %}
                    {% set feedRow = feedRow|merge({
                        ('custom_variant' ~ customIndex ~ '_category'): customEntry.category,
                        ('custom_variant' ~ customIndex ~ '_option'): customEntry.option
                    }) %}
                    {% set variantDict = variantDict|merge({
                        (customEntry.category): customEntry.option
                    }) %}
                {% endif %}
            {% endfor %}
        {% endif %}

        {% if variantDict is not empty %}
            {# Attaching OpenAI variants object for this exported item #}
            {% set feedRow = feedRow|merge({
                'variant_dict': variantDict
            }) %}
        {% endif %}
    {% endif %}
{% endif %}

{# Product measurements: OpenAI ACP uses separate value + unit fields (no product_detail equivalent). #}
{% set measurements = agentic_product_measurements(product) %}
{% if measurements.weight %}
    {% set feedRow = feedRow|merge({
        'weight': measurements.weight.value,
        'item_weight_unit': measurements.weight.unit
    }) %}
{% endif %}
{% set dimensionsUnit = null %}
{% if measurements.length %}
    {% set feedRow = feedRow|merge({'length': measurements.length.value}) %}
    {% set dimensionsUnit = measurements.length.unit %}
{% endif %}
{% if measurements.width %}
    {% set feedRow = feedRow|merge({'width': measurements.width.value}) %}
    {% set dimensionsUnit = measurements.width.unit %}
{% endif %}
{% if measurements.height %}
    {% set feedRow = feedRow|merge({'height': measurements.height.value}) %}
    {% set dimensionsUnit = measurements.height.unit %}
{% endif %}
{% if dimensionsUnit %}
    {% set feedRow = feedRow|merge({'dimensions_unit': dimensionsUnit}) %}
{% endif %}

{# Skip rows that are missing core required feed data and would be invalid for OpenAI. #}
{% if title and imageUrl and price %}
    {{ feedRow|json_encode(constant('JSON_UNESCAPED_SLASHES'))|raw }}
{% endif %}
`;Shopware.Service("exportTemplateService").registerProductExportTemplate({name:"open_ai",translationKey:"sw-sales-channel.detail.agenticCommerce.templates.template-label.open-ai",salesChannelTypeId:Shopware.Defaults.agenticCommerceTypeId,providerName:"open-ai",headerTemplate:"",bodyTemplate:F.trim(),footerTemplate:"",encoding:"UTF-8",fileFormat:"jsonl",includeVariants:!1,generateByCronjob:!0,interval:86400});var M=`<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0" xmlns:atom="http://www.w3.org/2005/Atom">
    <channel>
        <atom:link href="{{ productExport.salesChannelDomain.url|escape }}/store-api/product-export/{{ productExport.accessKey|escape }}/{{ productExport.fileName|escape }}" rel="self" type="application/rss+xml" />
        <title>{{ context.salesChannel.name|escape }}</title>
        <description>{{ context.salesChannel.name|escape }}</description>
        <link>{{ productExport.salesChannelDomain.url|escape }}</link>
        <language>{{ productExport.salesChannelDomain.language.locale.code|escape }}</language>`;var G=`{%- set title = product.translated.name|default(product.name)|default('')|trim -%}
{%- set description = product.translated.description|default(title)|default('')|striptags|trim -%}
{%- set price = product.calculatedPrice -%}
{%- if product.calculatedPrices.count > 0 -%}
    {%- set price = product.calculatedPrices.last -%}
{%- endif -%}
{%- set unitPrice = price.unitPrice -%}
{%- set regularPriceValue = unitPrice -%}
{%- set salePriceValue = null -%}
{%- if price.listPrice is defined and price.listPrice -%}
    {%- set regularPriceValue = price.listPrice.price -%}
    {%- if price.listPrice.price > unitPrice -%}
        {%- set salePriceValue = unitPrice -%}
    {%- endif -%}
{%- endif -%}
{%- set imageUrl = '' -%}
{%- if product.cover is defined and product.cover and product.cover.media is defined and product.cover.media -%}
    {%- set imageUrl = product.cover.media.url -%}
{%- endif -%}
{%- set additionalImageUrls = [] -%}
{%- if product.media is defined and product.media -%}
    {%- for productMedia in product.media -%}
        {%- if productMedia.media is defined and productMedia.media and productMedia.media.url and productMedia.id != product.coverId -%}
            {%- set additionalImageUrls = additionalImageUrls|merge([productMedia.media.url]) -%}
        {%- endif -%}
    {%- endfor -%}
{%- endif -%}
{%- set hasVariantListing = productExport.includeVariants and (product.parentId or product.childCount > 0) -%}
{#- @deprecated tag:v2.0.0 - remove 3rd argument 'productId' once min. required Shopware version >= 6.7.14 -#}
{%- set canonicalUrl = entitySeoUrl('product', product.id, 'productId') -%}
{%- set productUrl = canonicalUrl ~ '?referringSalesChannel=' ~ provider.referringSalesChannel -%}
{%- if provider.affiliateCode -%}
    {%- set productUrl = productUrl ~ '&affiliateCode=' ~ provider.affiliateCode|url_encode -%}
{%- endif -%}
{%- if provider.campaignCode -%}
    {%- set productUrl = productUrl ~ '&campaignCode=' ~ provider.campaignCode|url_encode -%}
{%- endif -%}

{%- set itemId = product.productNumber ? product.productNumber : product.id -%}
{%- set availability = product.available ? 'in_stock' : (product.restockTime ? 'backorder' : 'out_of_stock') -%}
{%- set brand = (product.manufacturer is defined and product.manufacturer) ? product.manufacturer.translated.name : provider.sellerName -%}
{%- set gtin = product.ean|default('') -%}
{%- set mpn = product.manufacturerNumber|default('') -%}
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

{# Skip rows that are missing core required Google fields. #}
{%- if title and imageUrl and price -%}
<item>
    <g:id>{{ itemId|escape }}</g:id>
    <title>{{ title|escape }}</title>
    <description>{{ description|escape }}</description>
    <link>{{ productUrl|escape }}</link>
    <g:canonical_link>{{ canonicalUrl|escape }}</g:canonical_link>
    <g:image_link>{{ imageUrl|escape }}</g:image_link>
    {%- for additionalImageUrl in additionalImageUrls|slice(0, 10) %}
    <g:additional_image_link>{{ additionalImageUrl|escape }}</g:additional_image_link>
    {%- endfor %}
    <g:availability>{{ availability }}</g:availability>
    <g:price>{{ regularPriceValue|number_format(context.currency.itemRounding.decimals, '.', '') }} {{ context.currency.isoCode }}</g:price>
    {%- if salePriceValue is not null %}
    <g:sale_price>{{ salePriceValue|number_format(context.currency.itemRounding.decimals, '.', '') }} {{ context.currency.isoCode }}</g:sale_price>
    {%- endif %}
    {%- if mappedVariantOptions.condition is defined and mappedVariantOptions.condition %}
    <g:condition>{{ mappedVariantOptions.condition|escape }}</g:condition>
    {%- else %}
    <g:condition>new</g:condition>
    {%- endif %}
    <g:brand>{{ brand|escape }}</g:brand>
    {%- if gtin %}
    <g:gtin>{{ gtin|escape }}</g:gtin>
    {%- endif %}
    {%- if mpn %}
    <g:mpn>{{ mpn|escape }}</g:mpn>
    {%- endif %}
    {%- if not gtin and not mpn %}
    <g:identifier_exists>no</g:identifier_exists>
    {%- endif %}
    {%- if categoryPath %}
    <g:product_type>{{ categoryPath|escape }}</g:product_type>
    {%- endif %}
    {%- if hasVariantListing %}
    <g:item_group_id>{{ (product.parentId ? product.parentId : product.id)|escape }}</g:item_group_id>
    {%- endif %}
    {%- if mappedVariantOptions.color is defined and mappedVariantOptions.color %}
    <g:color>{{ mappedVariantOptions.color|escape }}</g:color>
    {%- endif %}
    {%- if mappedVariantOptions.size is defined and mappedVariantOptions.size %}
    <g:size>{{ mappedVariantOptions.size|escape }}</g:size>
    {%- endif %}
    {%- if mappedVariantOptions.size_system is defined and mappedVariantOptions.size_system %}
    <g:size_system>{{ mappedVariantOptions.size_system|escape }}</g:size_system>
    {%- endif %}
    {%- if mappedVariantOptions.gender is defined and mappedVariantOptions.gender %}
    <g:gender>{{ mappedVariantOptions.gender|escape }}</g:gender>
    {%- endif %}
    {%- if mappedVariantOptions.age_group is defined and mappedVariantOptions.age_group %}
    <g:age_group>{{ mappedVariantOptions.age_group|escape }}</g:age_group>
    {%- endif %}
    {%- if mappedVariantOptions.material is defined and mappedVariantOptions.material %}
    <g:material>{{ mappedVariantOptions.material|escape }}</g:material>
    {%- endif %}
    {%- for customEntry in customVariantEntries %}
        {%- set customIndex = loop.index0 %}
        {%- if customIndex < 3 %}
    <g:custom_label_{{ customIndex }}>{{ (customEntry.category ~ ': ' ~ customEntry.option)|escape }}</g:custom_label_{{ customIndex }}>
        {%- endif %}
    {%- endfor %}
    {%- if product.shippingFree %}
    <g:shipping>
        <g:country>{{ (provider.shippingCountry ?: provider.storeCountry)|escape }}</g:country>
        {%- if provider.shippingService %}
        <g:service>{{ provider.shippingService|escape }}</g:service>
        {%- endif %}
        <g:price>0.00 {{ context.currency.isoCode }}</g:price>
    </g:shipping>
    {%- endif %}
    {%- for characteristic in agentic_essential_characteristics(product, context) %}
    <g:product_detail>
        <g:section_name>{{ characteristic.section|escape }}</g:section_name>
        <g:attribute_name>{{ characteristic.name|escape }}</g:attribute_name>
        <g:attribute_value>{{ characteristic.value|escape }}</g:attribute_value>
    </g:product_detail>
    {%- endfor %}
    {%- set measurements = agentic_product_measurements(product) %}
    {%- if measurements.weight %}
    <g:product_weight>{{ measurements.weight.display|escape }}</g:product_weight>
    {%- endif %}
    {%- if measurements.length %}
    <g:product_length>{{ measurements.length.display|escape }}</g:product_length>
    {%- endif %}
    {%- if measurements.width %}
    <g:product_width>{{ measurements.width.display|escape }}</g:product_width>
    {%- endif %}
    {%- if measurements.height %}
    <g:product_height>{{ measurements.height.display|escape }}</g:product_height>
    {%- endif %}
    {%- if measurements.unitPricingMeasure %}
    <g:unit_pricing_measure>{{ measurements.unitPricingMeasure|escape }}</g:unit_pricing_measure>
    {%- endif %}
    {%- if measurements.unitPricingBaseMeasure %}
    <g:unit_pricing_base_measure>{{ measurements.unitPricingBaseMeasure|escape }}</g:unit_pricing_base_measure>
    {%- endif %}
</item>
{%- endif -%}
`;var z=`    </channel>
</rss>`;Shopware.Service("exportTemplateService").registerProductExportTemplate({name:"google",translationKey:"sw-sales-channel.detail.agenticCommerce.templates.template-label.google",salesChannelTypeId:Shopware.Defaults.agenticCommerceTypeId,providerName:"google",headerTemplate:M.trim(),bodyTemplate:G,footerTemplate:z.trim(),encoding:"UTF-8",fileFormat:"xml",includeVariants:!1,generateByCronjob:!0,interval:86400});var H=`<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0" xmlns:atom="http://www.w3.org/2005/Atom">
    <channel>
        <atom:link href="{{ productExport.salesChannelDomain.url|escape }}/store-api/product-export/{{ productExport.accessKey|escape }}/{{ productExport.fileName|escape }}" rel="self" type="application/rss+xml" />
        <title>{{ context.salesChannel.name|escape }}</title>
        <description>{{ context.salesChannel.name|escape }}</description>
        <link>{{ productExport.salesChannelDomain.url|escape }}</link>`;var B=`{%- set title = product.translated.name|default(product.name)|default('')|trim -%}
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
`;var j=`    </channel>
</rss>`;Shopware.Service("exportTemplateService").registerProductExportTemplate({name:"meta",translationKey:"sw-sales-channel.detail.agenticCommerce.templates.template-label.meta",salesChannelTypeId:Shopware.Defaults.agenticCommerceTypeId,providerName:"meta",headerTemplate:H.trim(),bodyTemplate:B,footerTemplate:j.trim(),encoding:"UTF-8",fileFormat:"xml",includeVariants:!0,generateByCronjob:!0,interval:86400});var q=`<!-- eslint-disable vue/valid-v-slot -->
{% block sw_sales_channel_list_grid_column_name %}
<template #column-name="{ item }">
    <sw-icon
        v-if="item.type && item.type.iconName === 'regular-sparkle'"
        name="regular-sparkle"
        size="18px"
    />
    <sw-icon
        v-else
        :name="item.type.iconName"
        size="18px"
    />
    <router-link
        :to="{
            name: 'sw.sales.channel.detail',
            params: { id: item.id }
        }"
    >{{ item.translated.name || item.name }}</router-link>
</template>
{% endblock %}

{% block sw_sales_channel_list_grid_column_status %}
{% parent %}
<template #column-ucpActive="{ item }">
    <sw-status
        v-if="ucpActiveMap[item.id]"
        color="green"
        data-testid="ac-sales-channel-list__ucp-status--exposed"
    >
        {{ $t('swagAgenticCommerce.salesChannelList.ucpExposed') }}
    </sw-status>
    <sw-status
        v-else
        color="gray"
        data-testid="ac-sales-channel-list__ucp-status--off"
    >
        {{ $t('swagAgenticCommerce.salesChannelList.ucpOff') }}
    </sw-status>
</template>
{% endblock %}
`;var{Component:Ne}=Shopware,$e={template:q,inject:["acl"],data(){return{ucpActiveMap:{}}},computed:{canViewUcpStatus(){return this.acl?.can?.("ucp.viewer")===!0},salesChannelColumns(){let e=this.$super("salesChannelColumns");if(!this.canViewUcpStatus||e.some(a=>a.property==="ucpActive"))return e;let t={property:"ucpActive",label:"swagAgenticCommerce.salesChannelList.columnUcp",allowResize:!1,sortable:!1,align:"center"},i=e.findIndex(a=>a.property==="status");return i>=0?e.splice(i+1,0,t):e.push(t),e}},created(){this.canViewUcpStatus&&this.loadUcpActiveStates()},methods:{loadUcpActiveStates(){if(!this.canViewUcpStatus)return;let e=Shopware.Service("ucpAdminApiService");e?.getSalesChannels&&e.getSalesChannels().then(t=>{let i={};(t?.data?.data??[]).forEach(a=>{i[a.id]=!!a.ucp?.active}),this.ucpActiveMap=i}).catch(()=>{})}}};Ne.override("sw-sales-channel-list",$e);var K=`{% block sw_agentic_commerce_tracking_config %}
<sw-card
    :title="$t('sw-sales-channel.agenticCommerceTracking.cardTitle')"
    class="sw-agentic-commerce-tracking-config"
    position-identifier="sw-agentic-commerce-tracking-config"
>
    {% block sw_agentic_commerce_tracking_config_description %}
    <p class="sw-agentic-commerce-tracking-config__description">
        {{ $t('sw-sales-channel.agenticCommerceTracking.description') }}
    </p>
    {% endblock %}

    {% block sw_agentic_commerce_tracking_config_affiliate %}
    <sw-text-field
        data-testid="ac-tracking__affiliate-code"
        :value="trackingConfig.affiliateCode"
        :label="$t('sw-sales-channel.agenticCommerceTracking.affiliateCodeLabel')"
        :placeholder="$t('sw-sales-channel.agenticCommerceTracking.affiliateCodePlaceholder')"
        :disabled="disabled || undefined"
        @input="onAffiliateCodeChange"
        @update:value="onAffiliateCodeChange"
    />
    {% endblock %}

    {% block sw_agentic_commerce_tracking_config_campaign %}
    <sw-text-field
        data-testid="ac-tracking__campaign-code"
        :value="trackingConfig.campaignCode"
        :label="$t('sw-sales-channel.agenticCommerceTracking.campaignCodeLabel')"
        :placeholder="$t('sw-sales-channel.agenticCommerceTracking.campaignCodePlaceholder')"
        :disabled="disabled || undefined"
        @input="onCampaignCodeChange"
        @update:value="onCampaignCodeChange"
    />
    {% endblock %}
</sw-card>
{% endblock %}
`;function g(e,t){let{Component:i}=Shopware;if(i.getComponentRegistry().has(e)){i.override(e,t);return}i.register(e,t)}g("sw-agentic-commerce-tracking-config",{template:K,emits:["change"],props:{salesChannel:{type:Object,required:!0},disabled:{type:Boolean,required:!1,default:!1}},computed:{trackingConfig(){return this.salesChannel.configuration||(this.salesChannel.configuration={}),this.salesChannel.configuration}},methods:{onAffiliateCodeChange(e){e instanceof Event||(this.trackingConfig.affiliateCode=e??"",this.$emit("change",{...this.trackingConfig}))},onCampaignCodeChange(e){e instanceof Event||(this.trackingConfig.campaignCode=e??"",this.$emit("change",{...this.trackingConfig}))}}});var W=`{% block sw_sales_channel_grid_columns_icon %}
<sw-grid-column
    flex="85px"
    data-index="icon"
    class="sw-sales-channel-modal-grid__icon-column"
    label="icon"
>
    <!-- eslint-disable-next-line vuejs-accessibility/click-events-have-key-events -->
    <span
        class="sw-sales-channel-modal-grid__icon"
        @click="onOpenDetail(item.id)"
    >
        <sw-icon
            v-if="isAgenticCommerceSalesChannelType(item.id)"
            name="regular-sparkle"
            size="20px"
        />
        <sw-icon
            v-else-if="item.iconName"
            :name="item.iconName"
        />
    </span>
</sw-grid-column>
{% endblock %}

{% block sw_sales_channel_grid_columns_content %}
<sw-grid-column
    flex="minmax(150px, 1fr)"
    data-index="content"
    label="content"
>
    <div class="sw-sales-channel-modal-grid__item-content">
        <h3
            class="sw-sales-channel-modal-grid__item-name"
            role="button"
            tabindex="0"
            @click="onOpenDetail(item.id)"
            @keydown.enter="onOpenDetail(item.id)"
        >
            <span>{{ item.translated.name }}</span>
            <sw-label
                v-if="isAgenticCommerceSalesChannelType(item.id)"
                appearance="pill"
                variant="success"
                size="small"
                class="sw-sales-channel-modal-grid__agentic-badge"
                data-testid="ac-sales-channel-modal__agentic-badge"
            >
                {{ $t('swagAgenticCommerce.modalGrid.agenticCommerceBadge') }}
            </sw-label>
        </h3>
        <div
            class="sw-sales-channel-modal-grid__item-description"
            role="button"
            tabindex="0"
            @click="onOpenDetail(item.id)"
            @keydown.enter="onOpenDetail(item.id)"
        >{{ item.translated.description }}</div>
    </div>
</sw-grid-column>
{% endblock %}

{% block sw_sales_channel_grid_columns_actions %}
<sw-grid-column
    flex="auto"
    align="center"
    data-index="actions"
    class="sw-sales-channel-modal-grid__actions"
    label="actions"
>
    <sw-button
        v-tooltip="{
            message: $t('sw-sales-channel.modal.messageNoProductStreams'),
            showOnDisabledElements: true,
            disabled: !addChannelAction.disabled(item.id)
        }"
        class="sw-sales-channel-modal__add-channel-action"
        size="small"
        variant="primary"
        :is-loading="addChannelAction.loading(item.id)"
        :disabled="addChannelAction.disabled(item.id)"
        data-analytics-id="sw_sales_channel.modal_grid.sales_channel_add"
        :data-analytics-sales-channel-type-id="item.id"
        @click="onAddChannel(item.id)"
    >
        {{ $t('sw-sales-channel.modal.buttonAddChannel') }}
    </sw-button>
</sw-grid-column>
{% endblock %}
`;var{Component:De,Defaults:Ve}=Shopware;De.override("sw-sales-channel-modal-grid",{template:W,methods:{isAgenticCommerceSalesChannelType(e){return e===Ve.agenticCommerceTypeId}}});var{Component:Le,Defaults:J}=Shopware;Le.override("sw-sales-channel-modal",{methods:{isProductComparisonSalesChannelType(e){return e===J.productComparisonTypeId||e===J.agenticCommerceTypeId}}});var{Component:Y}=Shopware,Fe=Y.getComponentRegistry().has("sw-url-field-deprecated")?"sw-url-field-deprecated":"sw-url-field",Me={methods:{handleEmptyUrl(){this.$super("handleEmptyUrl"),this.$emit("input",""),this.$emit("update:value","")}}};Y.extend("sw-agentic-commerce-url-field",Fe,Me);var X=`{% block sw_sales_channel_detail_actions_save %}
<sw-button-process
    v-tooltip.bottom="tooltipSave"
    class="sw-sales-channel-detail__save-action"
    :is-loading="isLoading || isSavingUcp || isLoadingAgenticCommerceExportConfig"
    :process-success="isSaveSuccessful"
    :disabled="!allowSaving || isLoading || isSavingUcp || isLoadingAgenticCommerceExportConfig || productComparison.invalidFileName"
    variant="primary"
    data-analytics-id="sw_sales_channel.detail.sales_channel_save"
    :data-analytics-sales-channel-type-id="salesChannel?.typeId ?? ''"
    :data-analytics-sales-channel-is-new="salesChannel?.isNew?.() ?? false"
    @process-finish="saveFinish"
    @update:process-success="saveFinish"
    @click.prevent="onSave"
>
    {{ $t('global.default.save') }}
</sw-button-process>
{% endblock %}

{% block sw_sales_channel_detail_content_tab_theme %}
<sw-tabs-item
    v-if="!isAgenticCommerce && !isProductComparison"
    :disabled="isLoading"
    :route="{ name: 'sw.sales.channel.detail.theme', params: { id: $route.params.id } }"
    :title="$t('sw-sales-channel.detail.tabTheme')"
>
    {{ $t('sw-sales-channel.detail.tabTheme') }}
</sw-tabs-item>
{% endblock %}

{% block sw_sales_channel_detail_content_tab_product_export_insights %}{% endblock %}
{% block sw_sales_channel_detail_content_tab_agentic_commerce_integration %}{% endblock %}

{% block sw_sales_channel_detail_content_view %}
<template v-if="!isAgenticCommerce || shouldRenderAgenticCommerceContent">
    {% parent %}
</template>
<div
    v-else
    class="sw-sales-channel-detail__content-denied"
    :class="{ 'sw-sales-channel-detail__content-denied--legacy': !usesMeteorComponents }"
>
    <mt-banner v-if="usesMeteorComponents" variant="attention">
        {{ $t('sw-sales-channel.detail.contentDenied') }}
    </mt-banner>
    <sw-alert v-else variant="info">
        {{ $t('sw-sales-channel.detail.contentDenied') }}
    </sw-alert>
</div>
{% endblock %}

{% block sw_sales_channel_detail_content_tab_product_comparison %}
<sw-tabs-item
    v-if="isAgenticCommerce && !isLoading"
    :route="{ name: 'sw.sales.channel.detail.agenticCommerceIntegration', params: { id: $route.params.id } }"
    :title="$t('sw-sales-channel.detail.agenticCommerce.tabIntegration')"
>
    {{ $t('sw-sales-channel.detail.agenticCommerce.tabIntegration') }}
</sw-tabs-item>

<sw-tabs-item
    v-if="isAgenticCommerce && canViewUcpInsights && !isLoading && Boolean(salesChannel?.id)"
    :route="{ name: agenticCommerceStatisticsRoute, params: { id: $route.params.id } }"
    :title="$t('sw-sales-channel.detail.productExport.tabInsights')"
>
    {{ $t('sw-sales-channel.detail.productExport.tabInsights') }}
</sw-tabs-item>

<sw-tabs-item
    v-if="shouldRenderAgenticCommerceTab && !isLoading"
    :route="{ name: 'sw.sales.channel.detail.agenticCommerce', params: { id: $route.params.id } }"
    :title="$t('sw-sales-channel.detail.agenticCommerce.tabAgenticCommerce')"
>
    {{ $t('sw-sales-channel.detail.agenticCommerce.tabAgenticCommerce') }}
</sw-tabs-item>

{% parent %}
{% endblock %}
`;function Q(e,t,i){for(let a of e){if(!a.isNew()&&!i.hasChanges(a))continue;let n=t.find(s=>s.fileFamily===a.fileFamily&&s.fileName.toLowerCase()===a.fileName.toLowerCase());n?(n.enabled=a.enabled,n.templateOverrides=a.templateOverrides):t.push(a)}}function ze(e){if(typeof e!="string")return null;let t=e.match(/^(\d+)\.(\d+)/);return t?{major:Number(t[1]),minor:Number(t[2])}:null}function f(e,t,i,a=0){let n=ze(e);return n?n.major!==t?n.major>t:n.minor!==i?n.minor>i:Number(e.split(".")[2]??0)>=a:!1}function _(){return Shopware?.Context?.app?.config?.version??""}function x(e=_()){return f(e,6,6,2)}function Z(e=_()){return f(e,6,6,9)}function S(){return{active:!1,profileDomain:null,enabledCapabilities:["catalog","cart","discount","checkout","order"],enabledTransports:["rest"],platformPolicy:"all",platformAllowlist:[]}}var I=["all","listed"],ee=["enabledCapabilities","enabledTransports","platformAllowlist"],He=/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/,Be=["profileDomain"];function p(e={}){let t=S(),i={...t};return Object.keys(t).forEach(a=>{e[a]!==void 0&&(i[a]=e[a])}),ee.forEach(a=>{i[a]=Array.isArray(e[a])?e[a]:t[a]}),Be.forEach(a=>{i[a]=e[a]||null}),I.includes(i.platformPolicy)||(i.platformPolicy=t.platformPolicy),i}function C(e){let t={...e};return ee.forEach(i=>{t[i]=Array.isArray(e[i])?[...e[i]]:[]}),t}function te(e){let t=String(e??"").trim().toLowerCase();if(!t.includes("://"))return t.replace(/\.$/,"");try{return new URL(t).hostname.replace(/\.$/,"")}catch{return t}}function ie(e){let t=te(e);return t.length<=253&&t.includes(".")&&He.test(t)}function ae(e){return[...new Set(e.map(te).filter(Boolean))]}function O(e,t,i){let a=[...e],n=a.indexOf(t);return i&&n===-1&&a.push(t),!i&&n!==-1&&a.splice(n,1),a}function N(e){let t=e?.response?.data?.errors;if(Array.isArray(t)&&t.length>0){let a=t.map(n=>n?.detail||n?.title).filter(n=>typeof n=="string"&&n.length>0);if(a.length>0)return a.join(`
`)}let i=e?.response?.statusText;return typeof i=="string"&&i.length>0?i:e?.message||"Unknown UCP administration error."}var je="SWAG_AGENTIC_COMMERCE__UCP_CONFIG_WEBHOOK_HOST_NOT_LISTED";function ne(e,t){let i=e?.response?.data?.errors,a=Array.isArray(i)?i.find(n=>n?.code===je)?.meta?.parameters?.host:void 0;return a?t("sw-sales-channel.detail.agenticCommerce.ucp.webhookHostNotListed",{host:a}):N(e)}var{Defaults:w}=Shopware;function A(e){return[w.storefrontSalesChannelTypeId,w.apiSalesChannelTypeId].includes(e)}function se(e){return[w.storefrontSalesChannelTypeId,w.apiSalesChannelTypeId,w.productComparisonTypeId,w.agenticCommerceTypeId].includes(e)}var{Component:qe,Context:re,Defaults:k}=Shopware,Ke=Shopware.Utils.object,We=Shopware.Classes.ShopwareError,Je={template:X,inject:["systemConfigApiService","ucpAdminApiService","acl","repositoryFactory"],provide(){return{swSalesChannelShouldRenderAgenticCommerceTab:()=>this.shouldRenderAgenticCommerceTab,swSalesChannelDetailGetAgenticCommerceExportConfig:()=>this.agenticCommerceExportConfig,swSalesChannelGetUcpState:()=>this.ucpState}},data(){return{agenticCommerceExportConfig:[],previousTemplateName:null,isSavingUcp:!1,ucpState:{loaded:!1,isLoading:!1,form:S(),savedForm:S(),meta:{},preview:null,transactional:!1,generation:0},pendingAgenticFilesReconciliation:null,pendingAgenticFilesReload:null}},watch:{salesChannel(e){let t=this.pendingAgenticFilesReconciliation;if(t){if(this.$route.params.id?.toLowerCase()!==t.salesChannelId){this.pendingAgenticFilesReconciliation=null;return}e?.id===t.salesChannelId&&(e.salesChannelFiles=t.salesChannelFiles,this.pendingAgenticFilesReconciliation=null)}},"productComparison.templateOptions"(e){e?.length&&this.detectCurrentTemplate()},"productExport.provider"(){this.detectCurrentTemplate(),this.syncExportFileName()}},computed:{isAgenticCommerce(){return this.salesChannel?this.salesChannel.typeId===k.agenticCommerceTypeId:this.$route.params.typeId===k.agenticCommerceTypeId},shouldRenderAgenticUi(){return this.isAgenticCommerce&&!m},agenticCommerceStatisticsRoute(){return m?"sw.sales.channel.detail.productExportInsights":"sw.sales.channel.detail.agenticCommerceStatistics"},canViewUcpInsights(){return this.acl.can("ucp.viewer")},salesChannelDetailTabs(){let e=this.$super("salesChannelDetailTabs");return!Array.isArray(e)||!this.isAgenticCommerce||this.canViewUcpInsights?e:e.filter(t=>t.name!=="sw.sales.channel.detail.productExportInsights")},shouldRenderAgenticCommerceTab(){let e=this.salesChannel?.typeId??this.$route.params.typeId;return this.acl.can("ucp.viewer")&&(A(e)||this.ucpState.transactional)},isUcpConfigRoute(){return this.$route.name==="sw.sales.channel.detail.agenticCommerce"},usesMeteorComponents(){return x()},shouldRenderAgenticCommerceContent(){return(!this.isAgenticCommerce||this.$route.name!=="sw.sales.channel.detail.productExportInsights"||this.canViewUcpInsights)&&(this.$route.name!=="sw.sales.channel.detail.agenticCommerce"||this.shouldRenderAgenticCommerceTab)},isLoadingAgenticCommerceExportConfig(){return this.agenticCommerceExportConfig.some(e=>e.isLoading)},allowSaving(){return this.isUcpConfigRoute?this.acl.can("sales_channel.editor")||this.acl.can("ucp.editor")&&this.ucpState.loaded:this.$super("allowSaving")},isProductComparison(){return this.isAgenticCommerce?!0:this.salesChannel?this.salesChannel.typeId===k.productComparisonTypeId:this.$route.params.typeId===k.productComparisonTypeId},defaultAgenticCommerceExportConfig(){return[{provider:"open-ai",systemConfigDomain:"SwagAgenticCommerce.openAiProductExport",titleSnippet:"sw-sales-channel.detail.agenticCommerce.openAiSettingsTitle",positionIdentifier:"sw-sales-channel-detail-base-agentic-commerce-export-config-provider"},{provider:"google",systemConfigDomain:"SwagAgenticCommerce.googleProductExport",titleSnippet:"sw-sales-channel.detail.agenticCommerce.googleSettingsTitle",positionIdentifier:"sw-sales-channel-detail-base-agentic-commerce-export-config-provider"},{provider:"meta",systemConfigDomain:"SwagAgenticCommerce.metaProductExport",titleSnippet:"sw-sales-channel.detail.agenticCommerce.metaSettingsTitle",positionIdentifier:"sw-sales-channel-detail-base-agentic-commerce-export-config-provider"}]}},methods:{createdComponent(){this.$super("createdComponent"),this.isAgenticCommerce&&this.productExport?.isNew()&&this.onTemplateSelected("open_ai")},loadEntityData(){let e=!!this.$route.params.id,t=!!this.$route.params.typeId;if(!e&&t&&this.salesChannel?.id){this.loadAgenticCommerceExportConfig();return}if(e){if(t){this.loadAgenticCommerceExportConfig();return}this.salesChannel&&(this.salesChannel=null),this.loadSalesChannel(),this.loadCustomFieldSets()}},loadSalesChannel(){this.isLoading=!0,this.salesChannelRepository.get(this.$route.params.id.toLowerCase(),re.api,this.getLoadSalesChannelCriteria()).then(e=>{this.salesChannel=e,this.salesChannel.maintenanceIpWhitelist||(this.salesChannel.maintenanceIpWhitelist=[]),this.generateAccessUrl(),this.loadAgenticCommerceExportConfig(),this.loadUcpState(),this.isLoading=!1})},async loadUcpState(e=this.salesChannel?.id,t=this.salesChannel?.typeId){if(!e||!this.acl.can("ucp.viewer"))return;let i=!this.shouldRenderAgenticCommerceTab;if(i&&se(t))return;let a=this.ucpState.generation;this.ucpState.isLoading=!0;let n=!1,s=r=>{n||(n=!0,this.ucpState.isLoading=!1,this.createNotificationError({message:N(r)}))};try{let r=this.ucpAdminApiService.getSalesChannel(e).then(o=>{this.ucpState.meta=o.data.meta||{},this.ucpState.transactional=!!o.data.data?.transactional},s);if(i&&(await r,!this.ucpState.transactional))return;await Promise.all([r,this.ucpAdminApiService.getConfig(e).then(o=>{if(a!==this.ucpState.generation)return;let h=p(o.data.data||{});this.ucpState.form=h,this.ucpState.savedForm=p(h),this.ucpState.loaded=!0},s),this.ucpAdminApiService.getProfilePreview(e).then(o=>{a===this.ucpState.generation&&(this.ucpState.preview=o.data.data||null)},s)])}catch(r){s(r)}finally{this.ucpState.isLoading=!1}},async saveUcpState(e,t){if(!t||!e||!this.acl.can("ucp.editor"))return!0;let i=t.active&&!this.ucpState.savedForm?.active;try{await this.ucpAdminApiService.saveConfig(e,C(t)),this.ucpState.generation+=1,this.ucpState.form=p(t),this.ucpState.savedForm=p(t)}catch(a){return this.ucpState.generation+=1,this.ucpState.form=p(t),this.createNotificationError({message:ne(a,(n,s)=>this.$t(n,s))}),!1}if(i)try{await this.reloadAgenticFiles(e)}catch{this.pendingAgenticFilesReload=e}return!0},async reloadAgenticFiles(e){if(!!!Shopware?.Component?.getComponentRegistry?.().has("sw-sales-channel-detail-agentic-files"))return;let i=await this.salesChannelRepository.get(e,re.api,this.getLoadSalesChannelCriteria());if(this.salesChannel?.id===e){this.salesChannel.salesChannelFiles?.length&&Q(this.salesChannel.salesChannelFiles,i.salesChannelFiles,this.repositoryFactory.create("sales_channel_file")),this.salesChannel.salesChannelFiles=i.salesChannelFiles,this.pendingAgenticFilesReload=null;return}this.$route.params.id?.toLowerCase()===e&&(this.pendingAgenticFilesReconciliation={salesChannelId:e,salesChannelFiles:i.salesChannelFiles})},onTemplateSelected(e){if(this.productComparison.templates===null||this.productComparison.templates[e]===void 0)return;if(this.productComparison.selectedTemplate={...this.productComparison.templates[e]},this.productExport.isNew()){this.productComparison.templateName=e,this.onTemplateModalConfirm();return}if(!Object.keys(this.productComparison.selectedTemplate).some(i=>this.productExport[i]!==this.productComparison.selectedTemplate[i])){this.productComparison.templateName=e;return}this.previousTemplateName=this.productComparison.templateName,this.productComparison.showTemplateModal=!0},onTemplateModalClose(){this.productComparison.selectedTemplate=null,this.productComparison.templateName=this.previousTemplateName??null,this.previousTemplateName=null,this.productComparison.showTemplateModal=!1},onTemplateModalConfirm(){let e=this.productComparison.selectedTemplate;Object.keys(e).forEach(t=>{if(t==="providerName"){this.productExport.provider=e[t];return}this.productExport[t]=e[t]}),this.productComparison.templateName=e.name??null,this.productComparison.selectedTemplate=null,this.previousTemplateName=null,this.productComparison.showTemplateModal=!1,!this.productExport.isNew()&&this.createNotificationInfo({message:this.$t("sw-sales-channel.detail.productComparison.templates.message.template-applied-message")})},async onSave(){if(!this.allowSaving||this.isLoading||this.isSavingUcp)return;if(this.isLoadingAgenticCommerceExportConfig){this.resetSaveChainPointer();return}if(this.pendingAgenticFilesReload&&this.pendingAgenticFilesReload===this.salesChannel?.id&&this.acl.can("sales_channel.editor")){this.isLoading=!0,this.isSaveSuccessful=!1;try{await this.reloadAgenticFiles(this.salesChannel.id)}catch{this.createNotificationError({message:this.$t("sw-sales-channel.detail.messageAPIError")});return}finally{this.isLoading=!1}}if(this.isUcpConfigRoute&&!this.acl.can("sales_channel.editor")){if(!this.acl.can("ucp.editor")||!this.ucpState.loaded)return;let l=this.salesChannel?.id,u=p(this.ucpState.form),y=this.hasUcpChanges(u);this.isSavingUcp=!0,this.isLoading=!0,this.isSaveSuccessful=!1;try{if(y&&!await this.saveUcpState(l,u))return;this.isSaveSuccessful=!0,l&&y&&this.refreshUcpPreview(l)}finally{this.isSavingUcp=!1,this.isLoading=!1}return}if(!this.isAgenticCommerce){let l=this.salesChannel?.id,u=this.ucpState.loaded?p(this.ucpState.form):null,y=this.acl.can("ucp.editor")&&this.hasUcpChanges(u);if(this.isSaveSuccessful=!1,await this.$super("onSave"),this.isSaveSuccessful&&y){this.isSavingUcp=!0,this.isSaveSuccessful=!1;try{this.isSaveSuccessful=await this.saveUcpState(l,u),this.isSaveSuccessful&&this.refreshUcpPreview(l)}finally{this.isSavingUcp=!1}}return}let e=typeof this.saveSalesChannel!="function",t=f(_(),6,7,10),i=e||!t,a=this.salesChannel?.id,n=this.salesChannel?.typeId,s=this.agenticCommerceExportConfig,r=this.productExport?.provider,o=this.ucpState.loaded?p(this.ucpState.form):null,h=this.hasUcpChanges(o)?o:null;if(!this.validateAgenticCommerceExportConfig()){this.isSaveSuccessful=!1,this.isLoading=!1;let l=this.salesChannel?.isNew?.()?"messageRequiredSettingsMissing":"messageRequiredSettingsMissingOnGeneralTab";this.createNotificationError({message:this.$t(`sw-sales-channel.detail.agenticCommerce.${l}`)}),this.resetSaveChainPointer();return}this.isSavingUcp=i;try{if(this.isSaveSuccessful=!1,await this.$super("onSave"),!this.isSaveSuccessful)return;if(i){if(!await this.saveAgenticCommerceExportConfig(a,s,r)){this.isSaveSuccessful=!1;return}!e&&(!this.$route?.params?.id||this.$route.params.id.toLowerCase()===a)&&(!this.salesChannel||this.salesChannel.id===a)&&(this.agenticCommerceExportConfig=s)}if(!await this.saveUcpState(a,h)){this.isSaveSuccessful=!1;return}i&&h&&this.loadUcpState(a,n)}finally{this.isSavingUcp=!1}},hasUcpChanges(e){return!!e&&JSON.stringify(p(e))!==JSON.stringify(p(this.ucpState.savedForm))},refreshUcpPreview(e){return this.ucpAdminApiService.getProfilePreview(e).then(t=>{this.ucpState.preview=t.data.data||null}).catch(()=>{})},resetSaveChainPointer(){this._virtualCallStack&&(this._virtualCallStack.onSave=void 0)},validateAgenticCommerceExportConfig(){let e=new We({code:"c1051bb4-d103-4f74-8988-acbcafc7fdc3"}),t=this.productExport?.provider??this.defaultAgenticCommerceExportConfig[0]?.provider,i=!0,a=this.agenticCommerceExportConfig.filter(n=>n.isLoaded&&n.provider===t);for(let n of a){let s=n.elements.filter(r=>r.config?.required&&!n.values[r.name]);s.length!==0&&(n.errors={...n.errors,...Object.fromEntries(s.map(r=>[r.name,e]))},i=!1)}return i},async loadAgenticCommerceExportConfig(){this.agenticCommerceExportConfig=this.defaultAgenticCommerceExportConfig.map(e=>({...e,elements:[],values:{},errors:{},isLoading:!1,isLoaded:!1})),!(!this.isAgenticCommerce||!this.salesChannel?.id)&&await Promise.all(this.agenticCommerceExportConfig.map(async e=>{e.isLoading=!0;try{let[t,i]=await Promise.all([this.systemConfigApiService.getConfig(e.systemConfigDomain),this.systemConfigApiService.getValues(e.systemConfigDomain,this.salesChannel.id)]);e.elements=t.flatMap(a=>a.elements),e.values=i,e.isLoaded=!0}catch{this.createNotificationError({message:this.$t("sw-sales-channel.detail.messageAPIError")})}finally{e.isLoading=!1}}))},detectCurrentTemplate(){if(this.$route.params.typeId||!this.productComparison.templateOptions?.length||!this.productExport?.provider)return;let e=this.productComparison.templateOptions.find(t=>t.providerName===this.productExport.provider);e&&(this.productComparison.templateName=e.name)},syncExportFileName(){if(!this.productExport?.provider||!this.productExport?.fileName)return;let e=Shopware.Service("exportTemplateService").getProductExportTemplateRegistry(),t=Object.values(e).find(a=>a.providerName===this.productExport.provider);if(!t?.fileFormat)return;let i=this.productExport.fileName.replace(/\.[^.]*$/,"")+"."+t.fileFormat;i!==this.productExport.fileName&&(this.productExport.fileName=i),this.productExport.fileFormat!==t.fileFormat&&(this.productExport.fileFormat=t.fileFormat)},async saveAgenticCommerceExportConfig(e=null,t=null,i=null){let a=e??this.salesChannel?.id,n=t??this.agenticCommerceExportConfig;if(!((e!==null||this.isAgenticCommerce)&&!!a))return!0;let r=i??this.productExport?.provider??this.defaultAgenticCommerceExportConfig[0]?.provider,o=n.filter(l=>l.isLoaded&&l.provider===r);if(o.length===0)return!0;let h=o.reduce((l,u)=>({...l,...Ke.deepCopyObject(u.values)}),{});try{return await this.systemConfigApiService.batchSave({[a]:h}),!0}catch{return this.isSaveSuccessful=!1,this.createNotificationError({message:this.$t("sw-sales-channel.detail.messageSaveError",{name:this.salesChannel?.name||this.placeholder(this.salesChannel??{},"name")})}),!1}}}};qe.override("sw-sales-channel-detail",Je,10);var oe=`{% block sw_sales_channel_detail_base_general %}
{% parent %}

<template v-if="shouldRenderAgenticUi">
    <sw-card
        v-for="configEntry in resolvedAgenticCommerceExportConfig"
        :key="configEntry.provider"
        :position-identifier="getAgenticCommerceExportCardPositionIdentifier(configEntry)"
        :title="getAgenticCommerceExportCardTitle(configEntry)"
    >
        <sw-skeleton v-if="configEntry.isLoading" />

        <template v-else>
            <sw-form-field-renderer
                v-for="element in configEntry.elements"
                v-bind="getAgenticCommerceExportElementBind(element)"
                :key="\`\${configEntry.provider}-\${element.name}\`"
                :value="configEntry.values[element.name]"
                :error="configEntry.errors && configEntry.errors[element.name] ? configEntry.errors[element.name] : null"
                :disabled="!acl.can('sales_channel.editor') || isLoading || configEntry.isLoading"
                @input="onAgenticCommerceExportFieldUpdate(configEntry, element.name, $event)"
                @update:value="onAgenticCommerceExportFieldUpdate(configEntry, element.name, $event)"
            />
        </template>
    </sw-card>
</template>

<sw-agentic-commerce-tracking-config
    v-if="shouldRenderAgenticUi"
    :sales-channel="salesChannel"
    :disabled="!acl.can('sales_channel.editor') || undefined"
    @change="onTrackingConfigChange"
/>
{% endblock %}

{% block sw_sales_channel_detail_base_general_input_product_comparison_template %}
<div
    v-if="isProductComparison"
    data-testid="ac-export__template-select"
>
    <sw-select-field
        v-model="templateName"
        :disabled="!acl.can('sales_channel.editor')"
        :label="$t('sw-sales-channel.detail.productComparison.templates.label')"
        :placeholder="templateSelectPlaceholder"
        :options="templateSelectOptions"
        @change="$emit('template-selected', $event)"
        @update:value="(templateName) => $emit('template-selected', templateName)"
    >
        <option
            v-for="option in templateSelectOptions"
            :key="option.id"
            :value="option.value"
        >
            {{ option.label }}
        </option>
    </sw-select-field>
</div>
{% endblock %}

{% block sw_sales_channel_detail_base_general_input_product_comparison_filename %}
<template v-if="!isAgenticCommerce">
    {% parent %}
</template>
{% endblock %}

{% block sw_sales_channel_detail_base_general_input_product_comparison_encoding %}
<template v-if="!isAgenticCommerce">
    {% parent %}
</template>
{% endblock %}

{% block sw_sales_channel_detail_base_general_input_product_comparison_file_format %}
<template v-if="!isAgenticCommerce">
    {% parent %}
</template>
{% endblock %}

{% block sw_sales_channel_detail_base_options_api %}
<template v-if="!isAgenticCommerce">
    {% parent %}
</template>
{% endblock %}

{% block sw_sales_channel_shipping_payment %}
<template v-if="!isAgenticCommerce">
    {% parent %}
</template>
{% endblock %}
`;var{Component:Xe,Defaults:$}=Shopware,Qe=Shopware.Utils.object,Ze={template:oe,inject:{swSalesChannelDetailGetAgenticCommerceExportConfig:{from:"swSalesChannelDetailGetAgenticCommerceExportConfig",default:()=>[]}},props:{agenticCommerceExportConfig:{type:Array,required:!1,default:()=>[]}},data(){return{}},computed:{isAgenticCommerce(){return this.salesChannel&&this.salesChannel.typeId===$.agenticCommerceTypeId},coreShipsAgenticCommerce(){return m},shouldRenderAgenticUi(){return this.isAgenticCommerce&&!this.coreShipsAgenticCommerce},isProductComparison(){return this.isAgenticCommerce?!0:!!this.salesChannel&&this.salesChannel.typeId===$.productComparisonTypeId},resolvedAgenticCommerceExportConfig(){let e=[];if(Array.isArray(this.agenticCommerceExportConfig)&&this.agenticCommerceExportConfig.length>0?e=this.agenticCommerceExportConfig:typeof this.swSalesChannelDetailGetAgenticCommerceExportConfig=="function"&&(e=this.swSalesChannelDetailGetAgenticCommerceExportConfig()??[]),e.length===0)return[];let t=this.productExport?.provider||e[0]?.provider,i=e.filter(a=>a.provider===t);return i.length>0?i:[e[0]]},templateSelectOptions(){return this.templateOptions.filter(e=>this.isAgenticCommerce?e.salesChannelTypeId===$.agenticCommerceTypeId:!e.salesChannelTypeId).map(e=>({value:e.name,id:e.name,label:this.$t(e.translationKey)}))},templateSelectPlaceholder(){return this.isAgenticCommerce&&this.productExport?.isNew()?null:this.$t("sw-sales-channel.detail.productComparison.templates.placeholderSelectTemplate")},disabledCountries(){return this.isAgenticCommerce?[]:this.salesChannel?.countries?.filter(e=>e.active===!1)??[]},unservedLanguages(){return this.isAgenticCommerce?[]:this.salesChannel?.languages?.filter(e=>(this.salesChannel.domains?.filter(t=>t.languageId===e.id)||[]).length===0)??[]}},methods:{getAgenticCommerceExportElementBind(e){let t=Qe.deepCopyObject(e);return["single-select","multi-select"].includes(t.type)&&(t.config.labelProperty="name",t.config.valueProperty="id"),t.type==="text-editor"&&(t.config.componentName="sw-text-editor"),t.type==="url"&&!Z()&&(t.config.componentName="sw-agentic-commerce-url-field"),t},getAgenticCommerceExportCardTitle(e){return e?.titleSnippet?this.$t(e.titleSnippet):e?.provider??""},getAgenticCommerceExportCardPositionIdentifier(e){return e?.positionIdentifier?e.positionIdentifier:"sw-sales-channel-detail-base-agentic-commerce-export-config-provider"},onAgenticCommerceExportFieldUpdate(e,t,i){if(!(i instanceof Event)&&(e.values={...e.values,[t]:i},i&&e.errors?.[t])){let a={...e.errors};delete a[t],e.errors=a}},onTrackingConfigChange(e){this.salesChannel.configuration=e}}};Xe.override("sw-sales-channel-detail-base",Ze);var{Component:et}=Shopware,tt=Shopware.Utils;et.override("sw-sales-channel-create-base",{methods:{createdComponent(){this.onGenerateKeys(),this.isProductComparison&&this.onGenerateProductExportKey(!1),this.isAgenticCommerce&&this.prefillAgenticCommerceDefaults()},prefillAgenticCommerceDefaults(){this.productExport.fileName=`agentic-commerce-${tt.createId()}.jsonl`,this.productExport.provider="open-ai",this.productExport.encoding="UTF-8",this.productExport.generateByCronjob=!0,this.productExport.interval=86400}}});var it="sw.sales.channel.detail.agenticCommerce",at="sw.sales.channel.detail.agenticFiles";function le(e,t){return{name:t?it:at,params:{id:e}}}var ce="sw-sales-channel-detail-agentic-file",nt=Shopware.Component.getComponentRegistry?.();nt?.has(ce)&&Shopware.Component.override(ce,{inject:["swSalesChannelShouldRenderAgenticCommerceTab"],computed:{listRoute(){return le(this.$route.params.id,this.swSalesChannelShouldRenderAgenticCommerceTab())}}});var de=`{% block sw_sales_channel_detail_agentic_commerce %}
<div
    class="sw-sales-channel-detail-agentic-commerce"
    data-testid="ac-ucp"
>
    {% block sw_sales_channel_detail_agentic_commerce_loading %}
    <sw-skeleton v-if="isUcpLoading" />
    {% endblock %}

    {# Tab content renders inside the page's own sw-card-view (core template),
       so we must NOT nest another one here \u2014 a second sw-card-view is
       position:absolute with its own 40px padding and shifts the cards. #}
    <template v-else>
        <div
            v-if="!canEditConfig"
            class="sw-sales-channel-detail-agentic-commerce__read-only-banner"
            data-testid="ac-ucp__read-only-banner"
        >
            <mt-banner variant="attention">
                {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.readOnlyMessage') }}
            </mt-banner>
        </div>

        {% block sw_sales_channel_detail_agentic_commerce_unsaved_banner %}
        {# Always-visible unsaved-changes notice \u2014 visible from any sub-tab. #}
        <mt-banner
            v-if="isDirty"
            class="sw-sales-channel-detail-agentic-commerce__unsaved-banner"
            data-testid="ac-ucp__unsaved-banner"
            variant="attention"
            :title="$t('sw-sales-channel.detail.agenticCommerce.ucp.unsavedTitle')"
        >
            {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.unsavedMessage') }}
        </mt-banner>
        {% endblock %}

        {% block sw_sales_channel_detail_agentic_commerce_ucp_card %}
        <mt-card
            v-if="isTransactionalSalesChannel"
            class="sw-sales-channel-detail-agentic-commerce__ucp-card"
            position-identifier="sw-sales-channel-detail-agentic-commerce-ucp"
        >
            {% block sw_sales_channel_detail_agentic_commerce_ucp_title %}
            <template #title>
                <div class="sw-sales-channel-detail-agentic-commerce__card-title">
                    <h3 class="sw-sales-channel-detail-agentic-commerce__card-headline">
                        {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.cardTitle') }}
                    </h3>

                    <p class="sw-sales-channel-detail-agentic-commerce__card-description">
                        {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.cardIntro') }}
                    </p>
                </div>
            </template>
            {% endblock %}

            {% block sw_sales_channel_detail_agentic_commerce_ucp_subtabs %}
            <template #tabs>
                <mt-tabs
                    :items="subTabItems"
                    :default-item="resolvedSubTab"
                    @new-item-active="setSubTab"
                />
            </template>
            {% endblock %}

            {# ---- Exposure ---- #}
            {% block sw_sales_channel_detail_agentic_commerce_ucp_exposure %}
            <template v-if="resolvedSubTab === 'exposure'">
                <div class="sw-sales-channel-detail-agentic-commerce__section">
                    <mt-switch
                        class="sw-sales-channel-detail-agentic-commerce__expose-switch"
                        data-testid="ac-ucp__expose-switch"
                        :label="$t('sw-sales-channel.detail.agenticCommerce.ucp.exposeLabel')"
                        :disabled="!canEditConfig"
                        :checked="isActive"
                        @change="setActive"
                    />
                </div>

                <div class="sw-sales-channel-detail-agentic-commerce__section">
                    <p class="sw-sales-channel-detail-agentic-commerce__section-label">
                        {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.profileDomainLabel') }}
                    </p>
                    <mt-select
                        v-if="hasMultipleDomains"
                        :options="profileDomainOptions"
                        :disabled="!canEditConfig"
                        :model-value="selectedProfileDomain"
                        @update:model-value="(value) => setValue('profileDomain', value)"
                    />
                    <p v-else class="sw-sales-channel-detail-agentic-commerce__hint">
                        {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.profileDomainSingle') }}
                    </p>
                </div>

                {% block sw_sales_channel_detail_agentic_commerce_ucp_platform_policy %}
                <div
                    class="sw-sales-channel-detail-agentic-commerce__section"
                    data-testid="ac-ucp__platform-policy"
                >
                    <p class="sw-sales-channel-detail-agentic-commerce__section-label">
                        {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.platformPolicyLabel') }}
                        <mt-icon
                            v-tooltip="$t('sw-sales-channel.detail.agenticCommerce.ucp.platformPolicyHelpText')"
                            class="sw-sales-channel-detail-agentic-commerce__label-help"
                            name="solid-question-circle-s"
                            size="14px"
                        />
                    </p>
                    <mt-select
                        :options="platformPolicyOptions"
                        :disabled="!canEditConfig || !isActive"
                        :model-value="form.platformPolicy"
                        hide-clearable-button
                        @update:model-value="(value) => setValue('platformPolicy', value)"
                    />
                </div>
                {% endblock %}

                {% block sw_sales_channel_detail_agentic_commerce_ucp_platform_allowlist %}
                <div
                    class="sw-sales-channel-detail-agentic-commerce__section"
                    data-testid="ac-ucp__platform-allowlist"
                >
                    <sw-multi-tag-select
                        :label="platformAllowlistLabel"
                        :help-text="$t('sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistHelpText')"
                        :placeholder="$t('sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistPlaceholder')"
                        :validate="isValidPlatformHost"
                        :disabled="!canEditConfig || !isActive"
                        :value="form.platformAllowlist"
                        @update:value="setPlatformAllowlist"
                    >
                        <template #message-enter-valid-data>
                            <span>{{ $t('sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistInvalid') }}</span>
                        </template>
                    </sw-multi-tag-select>
                    <p class="sw-sales-channel-detail-agentic-commerce__hint">
                        {{ platformAllowlistHint }}
                    </p>
                </div>
                {% endblock %}

                <div class="sw-sales-channel-detail-agentic-commerce__section">
                    <div class="sw-sales-channel-detail-agentic-commerce__option-grid">
                        <div class="sw-sales-channel-detail-agentic-commerce__option-column">
                            <p class="sw-sales-channel-detail-agentic-commerce__section-label">
                                {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.capabilitiesLabel') }}
                            </p>
                            <div class="sw-sales-channel-detail-agentic-commerce__option-list">
                                <mt-checkbox
                                    v-for="capability in readyCapabilities"
                                    :key="capability.value"
                                    class="sw-sales-channel-detail-agentic-commerce__option-item"
                                    :data-testid="\`ac-ucp__capability--\${capability.value}\`"
                                    :label="$t(capability.label)"
                                    :help-text="$t(capability.tooltip)"
                                    :disabled="!canEditConfig || !isActive"
                                    :checked="isCapabilityEnabled(capability.value)"
                                    @update:checked="(checked) => updateCapability(capability.value, checked)"
                                />
                            </div>
                        </div>

                        {% block sw_sales_channel_detail_agentic_commerce_ucp_transports %}
                        <div class="sw-sales-channel-detail-agentic-commerce__option-column">
                            <p class="sw-sales-channel-detail-agentic-commerce__section-label">
                                {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.transportsLabel') }}
                            </p>
                            <div class="sw-sales-channel-detail-agentic-commerce__option-list">
                                <mt-checkbox
                                    v-for="transport in transportItems"
                                    :key="transport.value"
                                    class="sw-sales-channel-detail-agentic-commerce__option-item"
                                    :data-testid="\`ac-ucp__transport--\${transport.value}\`"
                                    :label="transport.label"
                                    :help-text="$t(transport.description)"
                                    :disabled="!canEditConfig || !isActive"
                                    :checked="isTransportEnabled(transport.value)"
                                    @update:checked="(checked) => updateTransport(transport.value, checked)"
                                />
                            </div>
                        </div>
                        {% endblock %}
                    </div>

                    {% block sw_sales_channel_detail_agentic_commerce_ucp_docs_link %}
                    <p class="sw-sales-channel-detail-agentic-commerce__docs-hint">
                        <sw-external-link
                            class="sw-sales-channel-detail-agentic-commerce__docs-link"
                            :href="$t('sw-sales-channel.detail.agenticCommerce.ucp.docsUrl')"
                        >
                            {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.docsLinkLabel') }}
                        </sw-external-link>
                    </p>
                    {% endblock %}
                </div>
            </template>
            {% endblock %}

            {# ---- Preview ---- #}
            {% block sw_sales_channel_detail_agentic_commerce_ucp_preview %}
            <template v-if="resolvedSubTab === 'preview'">
                <div class="sw-sales-channel-detail-agentic-commerce__section">
                    <p class="sw-sales-channel-detail-agentic-commerce__section-label">
                        {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.previewLabel') }}
                    </p>
                    <pre
                        class="sw-sales-channel-detail-agentic-commerce__preview"
                        data-testid="ac-ucp__preview"
                    >{{ previewJson }}</pre>
                </div>
            </template>
            {% endblock %}
        </mt-card>
        {% endblock %}

        {# @deprecated tag:v2.0.0 - Block will be removed. The export view moved to the Integration tab, see block \`sw_sales_channel_detail_agentic_commerce_integration_card\`. #}
        {% block sw_sales_channel_detail_agentic_commerce_export_card %}{% endblock %}

        {% block sw_sales_channel_detail_agentic_commerce_files_card %}
        {# Reuse the core Agentic files management component (it ships its own
           card + File/Status/Description table + pagination) when core
           provides it. Older lanes have no useful Agentic files surface here. #}
        <sw-sales-channel-detail-agentic-files
            v-if="coreAgenticFilesAvailable"
            :sales-channel="salesChannel"
        />
        {% endblock %}
    </template>
</div>
{% endblock %}
`;var pe=`{% block sw_sales_channel_detail_agentic_commerce %}
{# Legacy (Shopware 6.5) layout: stacked sw-card form, no in-card sub-tabs. #}
<div
    class="sw-sales-channel-detail-agentic-commerce"
    data-testid="ac-ucp"
>
    <sw-skeleton v-if="isUcpLoading" />

    <template v-else>
        <div
            v-if="!canEditConfig"
            class="sw-sales-channel-detail-agentic-commerce__read-only-banner sw-sales-channel-detail-agentic-commerce__read-only-banner--legacy"
            data-testid="ac-ucp__read-only-banner"
        >
            <sw-alert variant="info">
                {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.readOnlyMessage') }}
            </sw-alert>
        </div>

        <sw-alert
            v-if="isDirty"
            variant="warning"
            data-testid="ac-ucp__unsaved-banner"
        >
            {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.unsavedMessage') }}
        </sw-alert>

        <sw-card
            v-if="isTransactionalSalesChannel"
            position-identifier="sw-sales-channel-detail-agentic-commerce-ucp"
            :title="$t('sw-sales-channel.detail.agenticCommerce.ucp.cardTitle')"
            :subtitle="$t('sw-sales-channel.detail.agenticCommerce.ucp.cardIntro')"
        >
            <div data-testid="ac-ucp__expose-switch">
                <sw-switch-field
                    :label="$t('sw-sales-channel.detail.agenticCommerce.ucp.exposeLabel')"
                    :disabled="!canEditConfig"
                    :value="isActive"
                    @change="setActive"
                />
            </div>

            <sw-single-select
                v-if="hasMultipleDomains"
                :label="$t('sw-sales-channel.detail.agenticCommerce.ucp.profileDomainLabel')"
                :options="profileDomainOptions"
                :disabled="!canEditConfig"
                :value="form.profileDomain"
                @change="(value) => setValue('profileDomain', value)"
            />

            <div
                class="sw-sales-channel-detail-agentic-commerce__section"
                data-testid="ac-ucp__platform-policy"
            >
                <sw-single-select
                    :label="$t('sw-sales-channel.detail.agenticCommerce.ucp.platformPolicyLabel')"
                    :help-text="$t('sw-sales-channel.detail.agenticCommerce.ucp.platformPolicyHelpText')"
                    :options="platformPolicyOptions"
                    :disabled="!canEditConfig || !isActive"
                    :value="form.platformPolicy"
                    @change="(value) => setValue('platformPolicy', value)"
                    @update:value="(value) => setValue('platformPolicy', value)"
                />
            </div>

            <div
                class="sw-sales-channel-detail-agentic-commerce__section"
                data-testid="ac-ucp__platform-allowlist"
            >
                <sw-multi-tag-select
                    :label="platformAllowlistLabel"
                    :help-text="$t('sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistHelpText')"
                    :placeholder="$t('sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistPlaceholder')"
                    :validate="isValidPlatformHost"
                    :disabled="!canEditConfig || !isActive"
                    :value="form.platformAllowlist"
                    @change="setPlatformAllowlist"
                    @update:value="setPlatformAllowlist"
                >
                    <template #message-enter-valid-data>
                        <span>{{ $t('sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistInvalid') }}</span>
                    </template>
                </sw-multi-tag-select>
                <p class="sw-sales-channel-detail-agentic-commerce__hint">
                    {{ platformAllowlistHint }}
                </p>
            </div>

            <div class="sw-sales-channel-detail-agentic-commerce__section">
                <div class="sw-sales-channel-detail-agentic-commerce__option-grid">
                    <div class="sw-sales-channel-detail-agentic-commerce__option-column">
                        <p class="sw-sales-channel-detail-agentic-commerce__section-label">
                            {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.capabilitiesLabel') }}
                        </p>
                        <div class="sw-sales-channel-detail-agentic-commerce__option-list">
                            <div
                                v-for="capability in readyCapabilities"
                                :key="capability.value"
                                class="sw-sales-channel-detail-agentic-commerce__option-item"
                                :data-testid="\`ac-ucp__capability--\${capability.value}\`"
                            >
                                <sw-checkbox-field
                                    :label="$t(capability.label)"
                                    :disabled="!canEditConfig || !isActive"
                                    :value="isCapabilityEnabled(capability.value)"
                                    @change="(checked) => updateCapability(capability.value, checked)"
                                />
                            </div>
                        </div>
                    </div>

                    <div class="sw-sales-channel-detail-agentic-commerce__option-column">
                        <p class="sw-sales-channel-detail-agentic-commerce__section-label">
                            {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.transportsLabel') }}
                        </p>
                        <div class="sw-sales-channel-detail-agentic-commerce__option-list">
                            <div
                                v-for="transport in transportItems"
                                :key="transport.value"
                                class="sw-sales-channel-detail-agentic-commerce__option-item"
                                :data-testid="\`ac-ucp__transport--\${transport.value}\`"
                            >
                                <sw-checkbox-field
                                    :label="transport.label"
                                    :disabled="!canEditConfig || !isActive"
                                    :value="isTransportEnabled(transport.value)"
                                    @change="(checked) => updateTransport(transport.value, checked)"
                                />
                            </div>
                        </div>
                    </div>
                </div>

                {% block sw_sales_channel_detail_agentic_commerce_ucp_docs_link %}
                <p class="sw-sales-channel-detail-agentic-commerce__docs-hint">
                    <sw-external-link
                        class="sw-sales-channel-detail-agentic-commerce__docs-link"
                        :href="$t('sw-sales-channel.detail.agenticCommerce.ucp.docsUrl')"
                    >
                        {{ $t('sw-sales-channel.detail.agenticCommerce.ucp.docsLinkLabel') }}
                    </sw-external-link>
                </p>
                {% endblock %}
            </div>
        </sw-card>

        <sw-card
            v-if="isTransactionalSalesChannel"
            position-identifier="sw-sales-channel-detail-agentic-commerce-preview"
            :title="$t('sw-sales-channel.detail.agenticCommerce.ucp.previewLabel')"
        >
            <pre
                class="sw-sales-channel-detail-agentic-commerce__preview"
                data-testid="ac-ucp__preview"
            >{{ previewJson }}</pre>
        </sw-card>

        <sw-sales-channel-detail-agentic-files
            v-if="coreAgenticFilesAvailable"
            :sales-channel="salesChannel"
        />
    </template>
</div>
{% endblock %}
`;var me="sw-sales-channel.detail.agenticCommerce.ucp",T="exposure",ot="preview",P=T,ue=[{name:T,label:`${me}.subTabExposure`},{name:ot,label:`${me}.subTabPreview`}];function ge(e,{active:t=!0}={}){let i=ue.map(a=>({name:a.name,label:typeof e=="function"?e(a.label):a.label,disabled:!t&&a.name!==T}));return f(_(),6,7)?i:i.filter(a=>!a.disabled)}function he(e,{active:t=!0}={}){return!ue.some(i=>i.name===e)||!t&&e!==T?P:e}var c="sw-sales-channel.detail.agenticCommerce.ucp",fe=[{value:"catalog",label:`${c}.capabilityCatalogLabel`,tooltip:`${c}.capabilityCatalogTooltip`},{value:"cart",label:`${c}.capabilityCartLabel`,tooltip:`${c}.capabilityCartTooltip`},{value:"discount",label:`${c}.capabilityDiscountLabel`,tooltip:`${c}.capabilityDiscountTooltip`},{value:"checkout",label:`${c}.capabilityCheckoutLabel`,tooltip:`${c}.capabilityCheckoutTooltip`},{value:"order",label:`${c}.capabilityOrderLabel`,tooltip:`${c}.capabilityOrderTooltip`}],$i=[{value:"identity_linking",label:`${c}.capabilityIdentityLinkingLabel`,reason:`${c}.capabilityIdentityLinkingReason`,docsUrl:"https://developer.shopware.com/docs/concepts/agentic-commerce/ucp.html"},{value:"payment_tokenization",label:`${c}.capabilityPaymentTokenizationLabel`,reason:`${c}.capabilityPaymentTokenizationReason`,docsUrl:"https://developer.shopware.com/docs/concepts/agentic-commerce/ucp.html"}];var lt=[{value:"rest",label:"REST",description:"sw-sales-channel.detail.agenticCommerce.ucp.transportRestDescription"},{value:"a2a",label:"A2A",description:"sw-sales-channel.detail.agenticCommerce.ucp.transportA2aDescription"},{value:"embedded",label:"Embedded",description:"sw-sales-channel.detail.agenticCommerce.ucp.transportEmbeddedDescription"},{value:"mcp",label:"MCP",description:"sw-sales-channel.detail.agenticCommerce.ucp.transportMcpDescription",requiresStoreApiMcp:!0}];function _e(e={}){return lt.filter(t=>!t.requiresStoreApiMcp||e.supportsStoreApiMcp===!0)}function Ce(e,t){return we(e)!==we(t)}function we(e){return JSON.stringify(e,ct)}function ct(e,t){return Array.isArray(t)&&t.every(i=>typeof i=="string")?[...t].sort():t&&typeof t=="object"&&!Array.isArray(t)?Object.keys(t).sort().reduce((i,a)=>(i[a]=t[a],i),{}):t}var{Mixin:dt,Defaults:pt}=Shopware,v={all:{label:"sw-sales-channel.detail.agenticCommerce.ucp.platformPolicyAll",listLabel:"sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistLabelAll",hint:"sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistHintAll"},listed:{label:"sw-sales-channel.detail.agenticCommerce.ucp.platformPolicyListed",listLabel:"sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistLabel",hint:"sw-sales-channel.detail.agenticCommerce.ucp.platformAllowlistHintListed"}};g("sw-sales-channel-detail-agentic-commerce",{template:x()?de:pe,inject:["ucpAdminApiService","acl","swSalesChannelGetUcpState"],mixins:[dt.getByName("notification")],props:{salesChannel:{required:!0},productExport:{required:!1,default:null},productComparisonAccessUrl:{type:String,default:""},isLoading:{type:Boolean,default:!1}},data(){return{activeSubTab:P}},watch:{form:{deep:!0,handler(){this.scheduleEditedPreview()}}},beforeUnmount(){window.clearTimeout(this.previewTimer)},computed:{ucpState(){return this.swSalesChannelGetUcpState()},form(){return this.ucpState.form},meta(){return this.ucpState.meta??{}},preview(){return this.ucpState.preview},isUcpLoading(){return this.ucpState.isLoading||this.isLoading},canEditConfig(){return this.acl.can("ucp.editor")},isActive(){return!!this.form?.active},isDirty(){return Ce(this.ucpState.savedForm,this.form)},subTabItems(){return ge(e=>this.$t(e),{active:this.isActive})},resolvedSubTab(){return he(this.activeSubTab,{active:this.isActive})},isAgenticCommerce(){return this.salesChannel?.typeId===pt.agenticCommerceTypeId},isTransactionalSalesChannel(){return A(this.salesChannel?.typeId)||this.ucpState.transactional===!0},coreAgenticFilesAvailable(){return!!Shopware?.Component?.getComponentRegistry?.().has("sw-sales-channel-detail-agentic-files")},readyCapabilities(){return fe},transportItems(){return _e(this.meta)},profileDomainOptions(){return(Array.isArray(this.salesChannel?.domains)?this.salesChannel.domains:[]).map(t=>({value:t.url,label:t.url})).filter(t=>t.value)},hasMultipleDomains(){return this.profileDomainOptions.length>1},selectedProfileDomain(){return this.form?.profileDomain||this.profileDomainOptions[0]?.value||""},platformPolicyOptions(){return I.map(e=>({value:e,label:this.$t(v[e].label)}))},platformAllowlistLabel(){let e=v[this.form?.platformPolicy]??v.all;return this.$t(e.listLabel)},platformAllowlistHint(){let e=v[this.form?.platformPolicy]??v.all;return this.$t(e.hint)},previewJson(){return this.preview?JSON.stringify(this.preview,null,2):""}},methods:{setSubTab(e){this.activeSubTab=e},scheduleEditedPreview(){this.salesChannel?.id&&(window.clearTimeout(this.previewTimer),this.previewTimer=window.setTimeout(()=>this.refreshEditedPreview(),400))},refreshEditedPreview(){this.salesChannel?.id&&this.ucpAdminApiService.previewConfig(this.salesChannel.id,C(this.form)).then(e=>{this.ucpState.preview=e.data.data??null}).catch(()=>{})},setActive(e){e instanceof Event||(this.form.active=!!e)},setValue(e,t){t instanceof Event||(this.form[e]=t)},updateCapability(e,t){t instanceof Event||(this.form.enabledCapabilities=O(this.form.enabledCapabilities,e,t))},isCapabilityEnabled(e){return this.form.enabledCapabilities.includes(e)},updateTransport(e,t){t instanceof Event||(this.form.enabledTransports=O(this.form.enabledTransports,e,t))},isTransportEnabled(e){return this.form.enabledTransports.includes(e)},setPlatformAllowlist(e){Array.isArray(e)&&(this.form.platformAllowlist=ae(e))},isValidPlatformHost(e){return ie(e)}}});var ve=`{% block sw_sales_channel_detail_agentic_commerce_integration %}
<div class="sw-sales-channel-detail-agentic-commerce-integration">
    {% block sw_sales_channel_detail_agentic_commerce_integration_card %}
    <sw-card
        v-if="!isLoading"
        position-identifier="sw-sales-channel-detail-agentic-commerce-integration"
        :is-loading="isLoading"
        :title="$t(integrationSnippetPrefix + '.cardTitle')"
    >
        <sw-container>
            {% block sw_sales_channel_detail_agentic_commerce_integration_introduction %}
            <div class="sw-sales-channel-detail-agentic-commerce-integration__introduction">
                <h6 class="sw-sales-channel-detail-agentic-commerce-integration__introduction-title">
                    {{ $t(integrationSnippetPrefix + '.introduction.title') }}
                </h6>

                <p class="sw-sales-channel-detail-agentic-commerce-integration__introduction-description">
                    {{ $t(integrationSnippetPrefix + '.introduction.description') }}
                </p>
            </div>
            {% endblock %}

            {% block sw_sales_channel_detail_agentic_commerce_integration_steps %}
            <div class="sw-sales-channel-detail-agentic-commerce-integration__step-by-step">
                <h6 class="sw-sales-channel-detail-agentic-commerce-integration__step-by-step-title">
                    {{ $t('sw-sales-channel.detail.agenticCommerce.integration.stepByStepTitle') }}
                </h6>

                <ol
                    class="sw-sales-channel-detail-agentic-commerce-integration__step-by-step-list"
                    v-html="$t(integrationSnippetPrefix + '.stepByStep')"
                ></ol>
            </div>
            {% endblock %}

            {% block sw_sales_channel_detail_agentic_commerce_integration_feed_url %}
            <sw-text-field
                v-if="feedUrl"
                :value="feedUrl"
                :label="$t('sw-sales-channel.detail.agenticCommerce.integration.feedUrlLabel')"
                :disabled="true"
                :copyable="true"
            />
            {% endblock %}
        </sw-container>
    </sw-card>
    {% endblock %}
</div>
{% endblock %}
`;var ye="open-ai";g("sw-sales-channel-detail-agentic-commerce-integration",{template:ve,inject:["acl"],props:{salesChannel:{required:!0},productExport:{required:!0},productComparisonAccessUrl:{type:String,default:""},isLoading:{type:Boolean,default:!1}},computed:{providerName(){return this.productExport?.provider||ye},isOpenAi(){return this.providerName===ye},feedUrl(){return this.productComparisonAccessUrl||""},integrationSnippetPrefix(){return`sw-sales-channel.detail.agenticCommerce.integration.providers.${this.providerName}`}}});var be=`{% block sw_sales_channel_detail_agentic_commerce_statistics %}
<sw-container class="sw-sales-channel-detail-agentic-commerce-statistics">

    {% block sw_sales_channel_detail_agentic_commerce_statistics_orders_card %}
    <template v-if="acl.can('order.viewer')">
        <div>
            <sw-chart-card
                class="sw-sales-channel-detail-agentic-commerce-statistics__orders"
                :card-subtitle="getChartRangeSubtitle(statisticDateRangesOrderCount)"
                :series="orderCountSeries"
                :options="chartOptionsOrderCount"
                :fill-empty-values="getTimeUnitInterval(statisticDateRangesOrderCount)"
                type="line"
                position-identifier="sw-sales-channel-detail-agentic-commerce-statistics__orders"
                sort
                @sw-chart-card-range-update="onOrderCountRangeUpdate"
            >
                <template #header-title>
                    {{ $t('sw-sales-channel.detail.productExport.insights.orderCardHeadline') }}
                </template>

                <template #range-option="{ range }">
                    {{ $t(\`sw-sales-channel.detail.productExport.insights.dateRanges.\${range}\`) }}
                </template>

                <template #default>
                    <p class="sw-sales-channel-detail-agentic-commerce-statistics__summary">
                        {{ $t('sw-sales-channel.detail.productExport.insights.summary') }}:
                        <strong data-testid="ac-insights__orders-total">{{ orderCountTotal }}</strong>
                    </p>
                </template>
            </sw-chart-card>
        </div>
    </template>
    {% endblock %}

    {% block sw_sales_channel_detail_agentic_commerce_statistics_customers_card %}
    <template v-if="acl.can('customer.viewer')">
        <div>
            <sw-chart-card
                class="sw-sales-channel-detail-agentic-commerce-statistics__customers"
                :card-subtitle="getChartRangeSubtitle(statisticDateRangesCustomerCount)"
                :series="customerCountSeries"
                :options="chartOptionsCustomerCount"
                :fill-empty-values="getTimeUnitInterval(statisticDateRangesCustomerCount)"
                type="line"
                position-identifier="sw-sales-channel-detail-agentic-commerce-statistics__customers"
                sort
                @sw-chart-card-range-update="onCustomerCountRangeUpdate"
            >
                <template #header-title>
                    {{ $t('sw-sales-channel.detail.productExport.insights.customerCardHeadline') }}
                </template>

                <template #range-option="{ range }">
                    {{ $t(\`sw-sales-channel.detail.productExport.insights.dateRanges.\${range}\`) }}
                </template>

                <template #default>
                    <p class="sw-sales-channel-detail-agentic-commerce-statistics__summary">
                        {{ $t('sw-sales-channel.detail.productExport.insights.summary') }}:
                        <strong data-testid="ac-insights__customers-total">{{ customerCountTotal }}</strong>
                    </p>
                </template>
            </sw-chart-card>
        </div>
    </template>
    {% endblock %}

    {% block sw_sales_channel_detail_agentic_commerce_statistics_turnover_card %}
    <template v-if="acl.can('order.viewer')">
        <div>
            <sw-chart-card
                class="sw-sales-channel-detail-agentic-commerce-statistics__turnover"
                :card-subtitle="getChartRangeSubtitle(statisticDateRangesOrderSum)"
                :series="orderSumSeries"
                :options="chartOptionsOrderSum"
                :fill-empty-values="getTimeUnitInterval(statisticDateRangesOrderSum)"
                type="line"
                position-identifier="sw-sales-channel-detail-agentic-commerce-statistics__turnover"
                sort
                @sw-chart-card-range-update="onOrderSumRangeUpdate"
            >
                <template #header-title>
                    {{ $t('sw-sales-channel.detail.productExport.insights.turnoverCardHeadline') }}
                </template>

                <template #range-option="{ range }">
                    {{ $t(\`sw-sales-channel.detail.productExport.insights.dateRanges.\${range}\`) }}
                </template>

                <template #default>
                    <p class="sw-sales-channel-detail-agentic-commerce-statistics__summary">
                        {{ $t('sw-sales-channel.detail.productExport.insights.summary') }}:
                        <strong>{{ currencyFilter(orderSumTotal, systemCurrencyISOCode, 2) }}</strong>
                    </p>
                </template>
            </sw-chart-card>
        </div>
    </template>
    {% endblock %}
</sw-container>
{% endblock %}
`;var{Criteria:d}=Shopware.Data,U={"180Days":180,"30Days":30,"14Days":14,"7Days":7,"24Hours":24,yesterday:1};g("sw-sales-channel-detail-agentic-commerce-statistics",{template:be,inject:["repositoryFactory","acl"],props:{salesChannel:{required:!0}},data(){return{historyOrderDataCount:[],historyOrderDataSum:[],historyCustomerDataCount:[],statisticDateRangesOrderCount:{value:"30Days",options:U},statisticDateRangesOrderSum:{value:"30Days",options:U},statisticDateRangesCustomerCount:{value:"30Days",options:U},isLoading:!0}},computed:{orderRepository(){return this.repositoryFactory.create("order")},customerRepository(){return this.repositoryFactory.create("customer")},currencyFilter(){return Shopware.Filter.getByName("currency")},systemCurrencyISOCode(){return Shopware.Context.app.systemCurrencyISOCode},today(){let e=Shopware.Utils.format.dateWithUserTimezone();return e.setHours(0,0,0,0),e},orderCountCriteria(){let e=new d(1,500);return e.addFilter(d.equals("salesChannelTracking.salesChannelId",this.salesChannel.id)),e.addFilter(d.range("orderDate",{gte:this.formatDate(this.dateAgoValue(this.statisticDateRangesOrderCount))})),e.addSorting(d.sort("orderDateTime","DESC")),e},orderSumCriteria(){let e=new d(1,500);return e.addFilter(d.equals("salesChannelTracking.salesChannelId",this.salesChannel.id)),e.addFilter(d.equals("transactions.stateMachineState.technicalName","paid")),e.addFilter(d.range("orderDate",{gte:this.formatDate(this.dateAgoValue(this.statisticDateRangesOrderSum))})),e.addSorting(d.sort("orderDateTime","DESC")),e},customerCountCriteria(){let e=new d(1,500);return e.addFilter(d.equals("salesChannelTracking.salesChannelId",this.salesChannel.id)),e.addFilter(d.range("createdAt",{gte:this.formatDate(this.dateAgoValue(this.statisticDateRangesCustomerCount))})),e.addSorting(d.sort("createdAt","DESC")),e},chartOptionsOrderCount(){return this.buildCountChartOptions(this.statisticDateRangesOrderCount)},chartOptionsCustomerCount(){return this.buildCountChartOptions(this.statisticDateRangesCustomerCount)},chartOptionsOrderSum(){return{xaxis:{type:"datetime",min:this.dateAgoValue(this.statisticDateRangesOrderSum).getTime(),labels:{datetimeUTC:!1}},yaxis:{min:0,tickAmount:5,labels:{formatter:e=>this.currencyFilter(e,this.systemCurrencyISOCode,2)}},tooltip:{x:{format:this._tooltipFormat(this.statisticDateRangesOrderSum)}}}},orderCountSeries(){let e=this.aggregateCount(this.historyOrderDataCount,"orderDateTime",this.statisticDateRangesOrderCount);return e.length===0?[]:[{name:this.$t("sw-sales-channel.detail.productExport.insights.numbers"),data:e}]},customerCountSeries(){let e=this.aggregateCount(this.historyCustomerDataCount,"createdAt",this.statisticDateRangesCustomerCount);return e.length===0?[]:[{name:this.$t("sw-sales-channel.detail.productExport.insights.numbers"),data:e}]},orderSumSeries(){let e=this.aggregateTurnover(this.historyOrderDataSum,this.statisticDateRangesOrderSum);return e.length===0?[]:[{name:this.$t("sw-sales-channel.detail.productExport.insights.totalTurnover"),data:e}]},orderCountTotal(){return this.historyOrderDataCount.length},customerCountTotal(){return this.historyCustomerDataCount.length},orderSumTotal(){return this.historyOrderDataSum.reduce((e,t)=>e+(t.amountTotal??0),0)}},created(){this.fetchData()},methods:{async fetchData(){this.isLoading=!0;let e=[];this.acl.can("order.viewer")&&e.push(this.loadHistoryOrderCount(),this.loadHistoryOrderSum()),this.acl.can("customer.viewer")&&e.push(this.loadHistoryCustomerCount());try{await Promise.allSettled(e)}finally{this.isLoading=!1}},loadHistoryOrderCount(){return this.orderRepository.search(this.orderCountCriteria).then(e=>{this.historyOrderDataCount=e})},loadHistoryOrderSum(){return this.orderRepository.search(this.orderSumCriteria).then(e=>{this.historyOrderDataSum=e})},loadHistoryCustomerCount(){return this.customerRepository.search(this.customerCountCriteria).then(e=>{this.historyCustomerDataCount=e})},onOrderCountRangeUpdate(e){this.statisticDateRangesOrderCount.value=e,this.loadHistoryOrderCount()},onOrderSumRangeUpdate(e){this.statisticDateRangesOrderSum.value=e,this.loadHistoryOrderSum()},onCustomerCountRangeUpdate(e){this.statisticDateRangesCustomerCount.value=e,this.loadHistoryCustomerCount()},buildCountChartOptions(e){return{xaxis:{type:"datetime",min:this.dateAgoValue(e).getTime(),labels:{datetimeUTC:!1}},yaxis:{min:0,tickAmount:3,labels:{formatter:t=>parseInt(t,10)}},tooltip:{x:{format:this._tooltipFormat(e)}}}},aggregateCount(e,t,i){let a=this.getTimeUnitInterval(i)==="hour",n=e.reduce((s,r)=>this._bucketRow(s,r[t],a,r),{});return Object.entries(n).map(([s,r])=>({x:parseInt(s,10),y:r.length}))},aggregateTurnover(e,t){let i=this.getTimeUnitInterval(t)==="hour",a=e.reduce((n,s)=>this._bucketRow(n,s.orderDateTime,i,s),{});return Object.entries(a).map(([n,s])=>({x:parseInt(n,10),y:s.reduce((r,o)=>r+(o.amountTotal??0),0)}))},dateAgoValue(e){let t=Shopware.Utils.format.dateWithUserTimezone(),i=e.options[e.value]??0;return e.value==="24Hours"?(t.setHours(t.getHours()-i),t):(t.setDate(t.getDate()-i),t.setHours(0,0,0,0),t)},getTimeUnitInterval(e){return e.value==="yesterday"||e.value==="24Hours"?"hour":"day"},getChartRangeSubtitle(e){return`${this.formatChartHeadlineDate(this.dateAgoValue(e))}-${this.formatChartHeadlineDate(this.today)}`},formatDate(e){return Shopware.Utils.format.toISODate(e,!1)},formatChartHeadlineDate(e){let t=Shopware.Application.getContainer("factory").locale.getLastKnownLocale();return e.toLocaleDateString(t,{day:"numeric",month:"short"})},_bucketRow(e,t,i,a){let n=this._bucketKey(t,i);return n===null||(e[n]||(e[n]=[]),e[n].push(a)),e},_bucketKey(e,t){if(!e)return null;let i=e.match(/^(?<date>\d{4}-\d{2}-\d{2})T(?<hour>\d{2}):(?<minSec>\d{2}:\d{2})(?:\.(?<ms>\d{1,3}))?(?<trail>.*)$/);if(i===null)return null;let a=t?e.replace(i[0],`${i.groups.date}T${i.groups.hour}:00:00.000${i.groups.trail}`):e.replace(i[0],`${i.groups.date}T00:00:00.000${i.groups.trail}`);return Shopware.Utils.format.dateWithUserTimezone(new Date(a)).getTime()},_tooltipFormat(e){return this.getTimeUnitInterval(e)==="hour"?"dd MMM HH:mm":"dd MMM"}}});var xe=`{% block sw_sales_channel_detail_product_comparison_actions_preview_component %}
<sw-button
    v-if="shouldRenderAgenticUi"
    size="small"
    variant="secondary"
    class="sw-sales-channel-detail-product-comparison__reset-action"
    :is-loading="isLoadingReset"
    :disabled="isLoadingReset || !acl.can('sales_channel.editor')"
    @click="resetToDefault"
>
    {{ $t('sw-sales-channel.detail.agenticCommerce.buttonResetTemplate') }}
</sw-button>

{% parent %}
{% endblock %}
`;var{Component:ht,Defaults:ft}=Shopware;ht.override("sw-sales-channel-detail-product-comparison",{template:xe,data(){return{isLoadingReset:!1}},computed:{isAgenticCommerce(){return this.salesChannel?.typeId===ft.agenticCommerceTypeId},shouldRenderAgenticUi(){return this.isAgenticCommerce&&!m}},methods:{resetToDefault(){let e=this.productExport.provider||"open-ai",t=Shopware.Service("exportTemplateService").getProductExportTemplateRegistry(),i=Object.values(t).find(a=>a.providerName===e);if(!i){this.createNotificationError({message:this.$t("sw-sales-channel.detail.agenticCommerce.errorLoadingTemplate")});return}this.productExport.headerTemplate=i.headerTemplate,this.productExport.bodyTemplate=i.bodyTemplate,this.productExport.footerTemplate=i.footerTemplate,this.createNotificationInfo({message:this.$t("sw-sales-channel.detail.agenticCommerce.resetTemplateSuccess")})}}});var _t="sw-sales-channel-detail-agentic-commerce",wt="sw-sales-channel-detail-agentic-commerce-statistics",Ct="sw-sales-channel-detail-agentic-commerce-integration";function R(e){return async()=>await Shopware.Component.build(e)}var Se=[{name:"sw.sales.channel.detail.agenticCommerce",path:"agentic-commerce",component:R(_t),isChildren:!0,meta:{parentPath:"sw.sales.channel.list",privilege:"ucp.viewer"}},{name:"sw.sales.channel.detail.agenticCommerceIntegration",path:"agentic-commerce-integration",component:R(Ct),isChildren:!0,meta:{parentPath:"sw.sales.channel.list"}},{name:"sw.sales.channel.detail.agenticCommerceStatistics",path:"agentic-commerce-statistics",component:R(wt),isChildren:!0,meta:{parentPath:"sw.sales.channel.list",privilege:"ucp.viewer"}}],vt=Shopware.Module.getModuleRegistry(),D=vt.get("sw-sales-channel");if(D){let e=D.routes.get("sw.sales.channel.detail");if(e&&((e.children===void 0||e.children===null)&&(e.children=[]),Array.isArray(e.children))){let t=e.children.map(i=>i.name);Se.forEach(i=>{t.includes(i.name)||(e.children.push(i),D.routes.set(i.name,i))})}}Shopware.Application.viewInitialized.then(()=>{let e=Shopware.Application.view?.router;e&&(typeof e.hasRoute!="function"||typeof e.addRoute!="function"||Se.forEach(t=>{e.hasRoute(t.name)||e.addRoute("sw.sales.channel.detail",{name:t.name,path:t.path,component:t.component,meta:t.meta})}))});m||Promise.resolve().then(()=>(Te(),xt));})();
