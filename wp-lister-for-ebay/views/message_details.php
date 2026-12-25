<?php

	$d = $wpl_ebay_message['details'];

    $content = $wpl_ebay_message['msg_text'] ?? '';
    $content = str_replace('<![CDATA[',    '', $content );
    $content = str_replace(']]>',          '', $content );

?><html>
<head>
    <title>Message details</title>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <style type="text/css">
        body.wple_modal_container { font:12px/16px sans-serif; }
        td,p { color:#2f2f2f; font-size: 12px; line-height: 16px; }
        a { text-decoration: none; }
        a:hover { color: #000; }
    </style>
</head>

<body class="wple_modal_container">

    <h2>eBay message <?php echo wple_esc_data( $wpl_ebay_message['message_id'] ) ?></h2>

    <table width="100%" bmessage="0">
        <tr>
            <td width="20%">            
                <b>Date:</b>
            </td><td>
                <?php echo wple_esc_data( $wpl_ebay_message['received_date'] ) ?>
            </td>
        </tr>
        <tr>
            <td>            
                <b>Sender:</b>
            </td><td>
                <?php echo wple_esc_data( $d->Sender ) ?>
            </td>
        </tr>
        <tr>
            <td>            
                <b>Subject:</b>
            </td><td>
                <?php echo wple_esc_data( $d->Subject ) ?>
            </td>
        </tr>
        <tr>
            <td>            
                <b>Type:</b>
            </td><td>
                <?php echo wple_esc_data( $d->MessageType ) ?>
            </td>
        </tr>
        <tr>
            <td>            
                <b>Read:</b>
            </td><td>
                <?php echo $d->Read ? 'yes' : 'no' ?>
            </td>
        </tr>
        <tr>
            <td>            
                <b>Replied:</b>
            </td><td>
                <?php echo $d->Replied ? 'yes' : 'no' ?>
            </td>
        </tr>
        <!--
        <?php if ( $wpl_ebay_message['msg_content'] ) : ?>
        <tr>
            <td colspan="2">
                <?php #echo nl2br( $wpl_ebay_message['msg_content'] )?>
            </td>
        </tr>
        <?php endif; ?>
        <?php if ( $wpl_ebay_message['msg_text'] ) : ?>
        <tr>
            <td colspan="2">
                <?php #echo $wpl_ebay_message['msg_text'] ?>
            </td>
        </tr>
        <?php endif; ?>
        -->
    </table>
       
    <?php if ( $wpl_ebay_message['item_id'] ) : ?>
    <h2>Item Details</h2>

    <table width="100%" bmessage="0">
        <tr>
            <td width="20%">            
                <b>Item ID:</b>
            </td><td>
                <?php if ( isset( $wpl_ebay_message['item_id'] ) ) : ?>
                    <a href="admin.php?page=wplister&amp;s=<?php echo wple_esc_data( $wpl_ebay_message['item_id'] ) ?>" target="_blank">
                        <?php echo wple_esc_data( $wpl_ebay_message['item_id'] ) ?>
                    </a>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <td>            
                <b>Title:</b>
            </td><td>
                <?php echo wple_esc_data( $wpl_ebay_message['item_title'] ) ?>
            </td>
        </tr>
        <tr>
            <td>            
                <b>End Date:</b>
            </td><td>
                <?php echo wple_esc_data( $d->ItemEndTime ) ?>
            </td>
        </tr>
    </table>
    <?php endif; ?>

    <hr>
    <div id="wple_message_body_container" style="width:100%;">
        <?php // the message body is HTML written by someone else - show it in a sandboxed frame, where scripts can not run ?>
        <iframe sandbox="allow-popups allow-popups-to-escape-sandbox" style="width:100%; height:400px; border:0;" title="<?php echo esc_attr__( 'Message', 'wp-lister-for-ebay' ) ?>" srcdoc="<?php echo htmlspecialchars( '<base target="_blank">' . $content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) ?>"></iframe>
    </div>
    <hr>
              
    <!-- <h2>Debug Data</h2> -->
    <a href="#" onclick="jQuery(this).hide();jQuery('#wplister_message_details_debug').slideDown();return false;" class="button">Show Debug Data</a>
    <pre id="wplister_message_details_debug" style="display:none"><?php echo wple_esc_data( $wpl_ebay_message ) ?></pre>
           
    <pre><?php #print_r( $d ); ?></pre>
    <pre><?php #print_r( $wpl_ebay_message ); ?></pre>


</body>
</html>



