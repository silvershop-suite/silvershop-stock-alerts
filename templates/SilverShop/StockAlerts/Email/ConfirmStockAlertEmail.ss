<%-- Double-opt-in confirmation for a back-in-stock or price-drop alert.
     Rides core's shared shop-email shell (SilverShop\Includes\OrderEmailHeader / OrderEmailFooter), so it has the
     same header, footer and look as the other shop emails; overriding the shell restyles them all. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="stock-alert-confirm" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title"><% if $IsPriceDrop %><%t SilverShop\StockAlerts.ConfirmGreetingPriceDrop "Confirm your price-drop alert" %><% else %><%t SilverShop\StockAlerts.ConfirmGreeting "Confirm your back-in-stock alert" %><% end_if %></h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">
                                <% if $IsPriceDrop %>
                                    <p><%t SilverShop\StockAlerts.ConfirmInstructionPriceDrop "Someone (maybe you) asked us to watch the price of <strong>{product}</strong>. Confirm below and we'll send one email if the price drops — nothing else." product=$BuyableTitle.XML %></p>
                                <% else %>
                                    <p><%t SilverShop\StockAlerts.ConfirmInstruction "Someone (maybe you) asked us to watch <strong>{product}</strong> for you. Confirm below and we'll send one email the moment it's back in stock — nothing else." product=$BuyableTitle.XML %></p>
                                <% end_if %>
                                <p style="margin:22px 0;"><a class="silvershop-email__btn" href="$ConfirmLink"><%t SilverShop\StockAlerts.ConfirmButton "Confirm my alert" %></a></p>
                                <p class="silvershop-email__muted" style="font-size:12px;color:#888888;">
                                    <%t SilverShop\StockAlerts.ConfirmFallback "If the button doesn't work, copy this link into your browser:" %><br>
                                    <a href="$ConfirmLink">$ConfirmLink</a>
                                </p>
                                <p class="silvershop-email__muted" style="font-size:12px;color:#888888;">
                                    <%t SilverShop\StockAlerts.ConfirmIgnore "If this wasn't you, just ignore this email — nothing will be sent — or you can" %>
                                    <a href="$UnsubscribeLink"><%t SilverShop\StockAlerts.Unsubscribe "unsubscribe" %></a>.
                                </p>
                            </td>
                        </tr>
<% include SilverShop\Includes\OrderEmailFooter %>
