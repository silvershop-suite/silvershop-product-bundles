<%-- The contents of a bundle line as a list: what this customer chose, then what is always in it. For a cart/order row that
     doesn't print $SubTitle, which has the same in one line of text; printing both shows it twice. Include it with the
     bundle ORDER ITEM in scope, as in a loop over the items:  <% include SilverShop\ProductBundles\BundleCartSummary %>
     A placed order shows what was recorded then. Outputs nothing for non-bundle order items. --%>
<% if $LineContents %>
<ul class="bundle-cart-summary" style="list-style:none;margin:.25rem 0 0;padding:0;color:#666">
    <% loop $LineContents %>
        <li>{$Quantity}&times; $Title</li>
    <% end_loop %>
</ul>
<% end_if %>
