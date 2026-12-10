<!DOCTYPE html>
<html lang="$ContentLocale">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>$Title.XML &middot; $ShopName.XML</title>
    <style>
        body{margin:0;background:#f4f4f4;font-family:Arial,Helvetica,sans-serif;color:#333;line-height:1.5}
        .wrap{max-width:560px;margin:48px auto;background:#fff;border-radius:8px;padding:32px 36px}
        h1{margin:0 0 12px;font-size:22px}
        .btn{display:inline-block;margin-top:16px;border:0;background:#222;color:#fff;font:inherit;text-decoration:none;padding:10px 20px;border-radius:4px;cursor:pointer}
    </style>
</head>
<body>
    <div class="wrap">
        <% if $IsConfirmed %>
            <h1><%t SilverShop\StockAlerts.PageConfirmed "You're on the list" %></h1>
            <% if $IsPriceDrop %>
                <p><%t SilverShop\StockAlerts.PageConfirmedMsgPriceDrop "Thanks for confirming. We'll email you if the price of <strong>{product}</strong> drops." product=$ProductTitle.XML %></p>
            <% else %>
                <p><%t SilverShop\StockAlerts.PageConfirmedMsg "Thanks for confirming. We'll email you the moment <strong>{product}</strong> is back in stock." product=$ProductTitle.XML %></p>
            <% end_if %>
            <% if $ProductLink %><a class="btn" href="$ProductLink"><%t SilverShop\StockAlerts.PageBackToProduct "Back to the product" %></a><% end_if %>
        <% else_if $IsUnsubscribed %>
            <h1><%t SilverShop\StockAlerts.PageUnsubscribed "You've been unsubscribed" %></h1>
            <p><%t SilverShop\StockAlerts.PageUnsubscribedMsg "You won't receive this stock alert anymore." %></p>
            <% include SilverShop/StockAlerts/Includes/SignUpAgain %>
        <% else_if $IsNotified %>
            <h1><%t SilverShop\StockAlerts.PageNotified "The email has been sent" %></h1>
            <p><%t SilverShop\StockAlerts.PageNotifiedMsg "We sent the email about <strong>{product}</strong> on {date}. One sign-up is one email." product=$ProductTitle.XML date=$Alert.NotifiedAt.Date %></p>
            <% include SilverShop/StockAlerts/Includes/SignUpAgain %>
        <% else_if $IsExpired %>
            <h1><%t SilverShop\StockAlerts.PageExpired "This sign-up has expired" %></h1>
            <p><%t SilverShop\StockAlerts.PageExpiredMsg "The sign-up for <strong>{product}</strong> wasn't confirmed in time, so no email will be sent." product=$ProductTitle.XML %></p>
            <% include SilverShop/StockAlerts/Includes/SignUpAgain %>
        <% else_if $IsFailed %>
            <h1><%t SilverShop\StockAlerts.PageFailed "The email couldn't be sent" %></h1>
            <p><%t SilverShop\StockAlerts.PageFailedMsg "We tried to send an email about <strong>{product}</strong> several times, but it didn't work." product=$ProductTitle.XML %></p>
            <% include SilverShop/StockAlerts/Includes/SignUpAgain %>
        <% else_if $IsGone %>
            <h1><%t SilverShop\StockAlerts.PageGone "This product isn't in the shop any more" %></h1>
            <p><%t SilverShop\StockAlerts.PageGoneMsg "We'll only send an email if it comes back." %></p>
        <% else_if $IsError %>
            <h1><%t SilverShop\StockAlerts.PageError "That didn't work" %></h1>
            <p>$Message.XML</p>
            <% if $ProductLink %><a class="btn" href="$ProductLink"><%t SilverShop\StockAlerts.PageBackToProduct "Back to the product" %></a><% end_if %>
        <% else %>
            <h1><%t SilverShop\StockAlerts.PageInvalid "This link is not valid" %></h1>
            <p><%t SilverShop\StockAlerts.PageInvalidMsg "This confirmation or unsubscribe link has expired or is incorrect." %></p>
        <% end_if %>
    </div>
</body>
</html>
