<?php

// Two-Factor Authentication add-on (ExtensionManager::TWOFA, Pro): each member's authenticator app secret, recovery
// codes and notices, all user meta starting with "_ppress_2fa_" (see TWOFA\Common). Its lockout and sign-in step
// transients start with "pp" and go with the other transients.
//
// This meta isn't per site on multisite, so it is only removed when every site removes its data: members of a site that
// keeps its data keep their second sign-in step.
if (null !== $site_ids && count($cleaned_site_ids) < count($site_ids)) return;

$wpdb->query($wpdb->prepare("DELETE FROM $wpdb->usermeta WHERE meta_key LIKE %s", $wpdb->esc_like('_ppress_2fa_') . '%'));
