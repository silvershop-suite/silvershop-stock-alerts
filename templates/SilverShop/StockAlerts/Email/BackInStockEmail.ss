<%-- "Back in stock" one-shot email.
     Rides core's shared shop-email shell (SilverShop\Includes\OrderEmailHeader / OrderEmailFooter), so it has the
     same header, footer and look as the other shop emails; overriding the shell restyles them all. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="back-in-stock" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title"><%t SilverShop\StockAlerts.BackHeading "Good news — it's back!" %></h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography" colspan="2">
                                <p><%t SilverShop\StockAlerts.BackBody "<strong>{product}</strong> is back in stock. Stock can go quickly, so grab it while it lasts." product=$BuyableTitle.XML %></p>
                                <p style="margin:22px 0;"><a class="silvershop-email__btn" href="$BuyableLink"><%t SilverShop\StockAlerts.BackButton "View the product" %></a></p>
                                <p class="silvershop-email__muted" style="font-size:12px;color:#888888;">
                                    <%t SilverShop\StockAlerts.BackUnsub "You received this because you asked to be notified. No further emails will be sent for this alert." %>
                                    <a href="$UnsubscribeLink"><%t SilverShop\StockAlerts.Unsubscribe "unsubscribe" %></a>.
                                </p>
                            </td>
                        </tr>
<% include SilverShop\Includes\OrderEmailFooter %>
