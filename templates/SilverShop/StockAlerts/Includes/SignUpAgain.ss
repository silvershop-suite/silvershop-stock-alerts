<%-- What a customer can do when no email will come: order it, sign up again with one click ($SignUpAgainLink, only after the
     link from the confirmation email), or go to the product. Scope: StockAlertPage.ss. --%>
<% if $IsAvailable %><p><%t SilverShop\StockAlerts.PageAvailable "<strong>{product}</strong> can be ordered now." product=$ProductTitle.XML %></p><% end_if %>
<% if $SignUpAgainLink %>
    <form method="post" action="$SignUpAgainLink"><button class="btn" type="submit"><%t SilverShop\StockAlerts.PageSignUpAgain "Sign up again" %></button></form>
    <% if $ProductLink %><p><a href="$ProductLink"><%t SilverShop\StockAlerts.PageBackToProduct "Back to the product" %></a></p><% end_if %>
<% else_if $ProductLink %>
    <a class="btn" href="$ProductLink"><%t SilverShop\StockAlerts.PageBackToProduct "Back to the product" %></a>
<% end_if %>
