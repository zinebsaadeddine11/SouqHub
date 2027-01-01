import React, { createContext, useContext, useEffect, useMemo, useState } from 'react';

export type Lang = 'fr' | 'ar';
export type CurrencyCode = 'MAD' | 'EUR' | 'USD';

export const CURRENCIES: Record<CurrencyCode, { code: CurrencyCode; labelFr: string; labelAr: string; rateFromMad: number }> = {
  MAD: { code: 'MAD', labelFr: 'MAD', labelAr: 'د.م.', rateFromMad: 1 },
  EUR: { code: 'EUR', labelFr: 'EUR', labelAr: 'أورو', rateFromMad: 0.092 },
  USD: { code: 'USD', labelFr: 'USD', labelAr: 'دولار', rateFromMad: 0.1 },
};

const dictionary: Record<string, { fr: string; ar: string }> = {
  // Announcements & Nav
  'announce.1': { fr: 'OBJETS CHOISIS, HISTOIRES À PARTAGER', ar: 'قطع مختارة، حكايات تستحق المشاركة' },
  'announce.2': { fr: 'DÉCOUVRIR LE SOUQ', ar: 'اكتشف السوق' },
  'announce.3': { fr: 'CRÉATEURS DU MAROC', ar: 'مبدعون من المغرب' },
  'nav.all': { fr: 'Tout voir', ar: 'عرض الكل' },
  'nav.home': { fr: 'Maison', ar: 'المنزل' },
  'nav.accessories': { fr: 'Accessoires', ar: 'إكسسوارات' },
  'nav.beauty': { fr: 'Beauté', ar: 'الجمال' },
  'nav.open_menu': { fr: 'Ouvrir le menu', ar: 'فتح القائمة' },
  'nav.search': { fr: 'Rechercher', ar: 'بحث' },
  'nav.account': { fr: 'Mon compte', ar: 'حسابي' },
  'nav.lang_label': { fr: 'Changer de langue', ar: 'تغيير اللغة' },

  // Search bar
  'search.placeholder': { fr: 'Rechercher une pièce, un créateur…', ar: 'ابحث عن قطعة أو صانع…' },
  'search.see_results': { fr: 'Voir les résultats', ar: 'عرض النتائج' },
  'search.close': { fr: 'Fermer la recherche', ar: 'إغلاق البحث' },
  'search.suggestions': { fr: 'SUGGESTIONS', ar: 'اقتراحات' },

  // Hero & Landing
  'hero.eyebrow': { fr: 'SOUQHUB — ATELIERS & SAVOIR-FAIRE', ar: 'سوق هب — ورشات ومهارات' },
  'hero.edition': { fr: 'UNE SÉLECTION DU MAROC', ar: 'مختارات من المغرب' },
  'hero.title_1': { fr: 'L’ARTISANAT', ar: 'الحرف المغربية' },
  'hero.title_2': { fr: 'EN HÉRITAGE.', ar: 'إرث يتجدد.' },
  'hero.lead': { fr: 'Des pièces choisies auprès de créateurs et ateliers du Maroc, à découvrir et à garder.', ar: 'قطع مختارة من مبدعين وورشات المغرب، لاكتشافها والاحتفاظ بها.' },
  'hero.cta': { fr: 'Explorer la collection', ar: 'استكشف التشكيلة' },
  'hero.story_cta': { fr: 'Notre histoire', ar: 'قصتنا' },
  'hero.bottom_1': { fr: 'Imaginé par des créateurs indépendants.', ar: 'إبداع حرفيين ومصممين مستقلين.' },
  'hero.bottom_2': { fr: 'Choisi par vous.', ar: 'باختياركم أنتم.' },
  'hero.image_alt': { fr: 'Céramiques et textile artisanal dans un riad marocain', ar: 'خزف ومنسوجات تقليدية في رياض مغربي' },
  'hero.image_label': { fr: 'SOUQHUB — ÉDITION 01 — MAROC', ar: 'سوق هب — الإصدار 01 — المغرب' },

  // Ticker
  'ticker.1': { fr: 'CRÉATEURS INDÉPENDANTS', ar: 'صناع مستقلون' },
  'ticker.2': { fr: 'PIÈCES CHOISIES', ar: 'قطع مختارة' },
  'ticker.3': { fr: 'FAIT POUR DURER', ar: 'صنع ليدوم' },
  'ticker.4': { fr: 'IMAGINÉ ICI', ar: 'صمم هنا' },

  // Collection
  'collection.eyebrow': { fr: 'LA SÉLECTION SOUQHUB · CHOISIE POUR VOUS', ar: 'مختارات سوق هب · اختيرت لكم' },
  'collection.title_1': { fr: 'LA SÉLECTION', ar: 'مختارات' },
  'collection.title_2': { fr: 'DU MOMENT.', ar: 'اللحظة.' },
  'collection.lead': { fr: 'Une sélection de pièces et de créateurs à découvrir.', ar: 'تشكيلة مختارة من القطع والمبدعين للاكتشاف.' },
  'collection.products_count': { fr: 'PRODUITS', ar: 'منتجات' },
  'collection.sort_relevance': { fr: 'Pertinence', ar: 'الأكثر ملاءمة' },
  'collection.sort_price_asc': { fr: 'Prix croissant', ar: 'السعر تصاعديا' },
  'collection.sort_price_desc': { fr: 'Prix décroissant', ar: 'السعر تنازليا' },
  'collection.sort_newest': { fr: 'Nouveautés', ar: 'الأحدث' },
  'collection.add_to_bag': { fr: 'Ajouter au panier', ar: 'أضف إلى السلة' },
  'collection.see_reviews': { fr: 'Voir les avis', ar: 'عرض التقييمات' },
  'collection.empty': { fr: 'Aucun produit ne correspond à votre recherche.', ar: 'لا توجد منتجات تطابق بحثك حاليا.' },
  'collection.prev': { fr: 'Précédent', ar: 'السابق' },
  'collection.next': { fr: 'Suivant', ar: 'التالي' },
  'collection.page': { fr: 'Page', ar: 'صفحة' },
  'collection.of': { fr: 'sur', ar: 'من' },
  'collection.added_announcement': { fr: 'ajouté au panier', ar: 'أضيف إلى السلة' },
  'carousel.label': { fr: 'Carrousel de produits', ar: 'معرض المنتجات المتحرك' },
  'carousel.previous': { fr: 'Produits précédents', ar: 'المنتجات السابقة' },
  'carousel.next': { fr: 'Produits suivants', ar: 'المنتجات التالية' },
  'carousel.pause': { fr: 'Mettre le défilement en pause', ar: 'إيقاف التمرير مؤقتاً' },
  'carousel.play': { fr: 'Reprendre le défilement', ar: 'استئناف التمرير' },

  // Story & Closing & Footer
  'story.note_1': { fr: 'Pensé ici', ar: 'من هنا' },
  'story.note_2': { fr: 'Pour durer', ar: 'ليدوم' },
  'story.image_alt': { fr: 'Céramiques et textile dans un intérieur aux tons naturels', ar: 'قطع خزفية ومنسوجات بألوان طبيعية' },
  'story.eyebrow': { fr: 'UNE SÉLECTION QUI A DU SENS', ar: 'اختيارات ذات معنى' },
  'story.title_1': { fr: 'DES OBJETS.', ar: 'قطع.' },
  'story.title_2': { fr: 'DES HISTOIRES.', ar: 'وحكايات.' },
  'story.body': {
    fr: 'Derrière chaque pièce, il y a un geste, un savoir-faire et une histoire. SouqHub rapproche les créateurs indépendants de celles et ceux qui aiment découvrir.',
    ar: 'وراء كل قطعة لمسة إبداعية، مهارة متوارثة، وحكاية. تقرب سوق هب الصناع المستقلين من كل من يقدر الأصالة والاكتشاف.',
  },
  'story.cta': { fr: 'Découvrir la sélection', ar: 'اكتشف المختارات' },
  'story.idx_1': { fr: '01 — CHOISI AVEC SOIN', ar: '01 — مختارة بعناية' },
  'story.idx_2': { fr: '02 — À DÉCOUVRIR', ar: '02 — للاكتشاف' },
  'closing.title_1': { fr: 'Trouvez', ar: 'اعثر على' },
  'closing.title_2': { fr: 'votre pièce', ar: 'قطعتك' },
  'closing.cta': { fr: 'Trouver ma prochaine découverte', ar: 'اعثر على اكتشافي القادم' },
  'closing.eyebrow': { fr: 'À découvrir', ar: 'للاكتشاف' },
  'footer.tagline': { fr: 'De belles trouvailles, près de chez vous.', ar: 'اكتشافات جميلة بالقرب منك.' },
  'footer.explore': { fr: 'Explorer', ar: 'استكشاف' },
  'footer.about': { fr: 'À PROPOS', ar: 'حول المنصة' },
  'footer.about_text': { fr: 'Une sélection de créateurs et de belles pièces du Maroc.', ar: 'تشكيلة مختارة من المبدعين والقطع الأصيلة في المغرب.' },
  'footer.rights': { fr: '© 2026 SOUQHUB', ar: '© 2026 سوق هب' },
  'footer.crafted': { fr: 'Imaginé pour la découverte', ar: 'صمم للاكتشاف' },
  'footer.overline': { fr: 'SouqHub · Ateliers et savoir-faire', ar: 'سوق هب · ورشات ومهارات' },
  'footer.community': { fr: 'La communauté', ar: 'المجتمع' },
  'footer.back_top': { fr: 'Retour en haut', ar: 'العودة إلى الأعلى' },
  'footer.signature': { fr: 'Des pièces d’ici, pour longtemps', ar: 'قطع من هنا، تبقى طويلاً' },

  // Profile & Auth
  'auth.back': { fr: 'RETOUR À LA SÉLECTION', ar: 'العودة إلى المختارات' },
  'auth.eyebrow': { fr: 'SOUQHUB — MON COMPTE', ar: 'سوق هب — حسابي' },
  'auth.welcome_1': { fr: 'BON', ar: 'مرحبا' },
  'auth.welcome_2': { fr: 'RETOUR.', ar: 'بعودتك.' },
  'auth.lead': { fr: 'Connectez-vous avec Google pour retrouver vos commandes.', ar: 'سجل الدخول بحساب جوجل لمتابعة طلباتك.' },
  'auth.art_tag': { fr: 'SOUQHUB — ÉDITION MAROC', ar: 'سوق هب — إصدار المغرب' },
  'auth.art_1': { fr: 'DES PIÈCES.', ar: 'قطع.' },
  'auth.art_2': { fr: 'DES HISTOIRES.', ar: 'حكايات.' },
  'profile.title_in': { fr: 'BON RETOUR.', ar: 'مرحبا بعودتك.' },
  'profile.title_out': { fr: 'VOTRE COMPTE.', ar: 'حسابك.' },
  'profile.lead_in': { fr: 'Retrouvez vos commandes et votre espace personnel.', ar: 'تابع طلباتك ومساحتك الخاصة.' },
  'profile.lead_out': { fr: 'Connectez-vous ou créez votre compte avec Google.', ar: 'سجل الدخول أو أنشئ حسابك عبر جوجل.' },
  'profile.checking': { fr: 'Vérification de votre compte…', ar: 'جاري التحقق من حسابك…' },
  'profile.orders': { fr: 'Mes commandes', ar: 'طلباتي' },
  'profile.seller_space': { fr: 'Espace vendeur', ar: 'فضاء البائع' },
  'profile.become_seller': { fr: 'Devenir vendeur', ar: 'كن بائعا' },
  'profile.backoffice': { fr: 'Back office', ar: 'لوحة الإدارة' },
  'profile.signout': { fr: 'Déconnexion', ar: 'تسجيل الخروج' },
  'profile.close': { fr: 'Fermer le compte', ar: 'إغلاق الحساب' },

  // Bag Drawer
  'bag.eyebrow': { fr: 'SOUQHUB — SÉLECTION', ar: 'سوق هب — المختارات' },
  'bag.title': { fr: 'MON PANIER', ar: 'سلتي' },
  'bag.close': { fr: 'Fermer le panier', ar: 'إغلاق السلة' },
  'bag.empty_title': { fr: 'Votre panier est vide.', ar: 'سلتك فارغة.' },
  'bag.empty_lead': { fr: 'Votre prochaine découverte vous attend.', ar: 'اكتشافك القادم في انتظارك.' },
  'bag.remove': { fr: 'Retirer', ar: 'إزالة' },
  'bag.subtotal': { fr: 'Sous-total', ar: 'المجموع الفرعي' },
  'bag.shipping_note': { fr: 'Frais de livraison et modes de paiement calculés à l’étape suivante.', ar: 'تحتسب مصاريف التوصيل وخيارات الدفع في الخطوة التالية.' },
  'bag.checkout': { fr: 'Finaliser la commande', ar: 'إتمام الطلب' },

  // Product Detail & Reviews
  'detail.loading': { fr: 'Chargement de la pièce…', ar: 'جاري تحميل القطعة…' },
  'detail.back': { fr: 'RETOUR À LA SÉLECTION', ar: 'العودة إلى المختارات' },
  'detail.default_desc': { fr: 'Une pièce sélectionnée auprès de nos créateurs indépendants.', ar: 'قطعة مختارة من مبدعينا المستقلين.' },
  'detail.available': { fr: 'Disponible', ar: 'متوفر' },
  'detail.unavailable': { fr: 'Actuellement indisponible', ar: 'غير متوفر حاليا' },
  'detail.ref': { fr: 'Réf.', ar: 'المرجع' },
  'detail.reviews_eyebrow': { fr: 'SOUQHUB — AVIS VÉRIFIÉS', ar: 'سوق هب — تقييمات موثقة' },
  'detail.reviews_title_1': { fr: 'VOTRE AVIS', ar: 'رأيك' },
  'detail.reviews_title_2': { fr: 'COMPTE.', ar: 'يهمنا.' },
  'reviews.title': { fr: 'AVIS VÉRIFIÉS', ar: 'تقييمات موثقة' },
  'reviews.none': { fr: 'Aucun avis pour le moment.', ar: 'لا توجد تقييمات بعد.' },
  'reviews.leave': { fr: 'Donner mon avis', ar: 'أضف تقييما' },
  'reviews.rating': { fr: 'Votre note', ar: 'تقييمك' },
  'reviews.body': { fr: 'Votre avis', ar: 'تعليقك' },
  'reviews.publish': { fr: 'Publier mon avis', ar: 'نشر التقييم' },
  'reviews.seller_reply': { fr: 'Réponse du vendeur', ar: 'رد البائع' },
  'reviews.report': { fr: 'Signaler cet avis', ar: 'الإبلاغ عن هذا التقييم' },

  // Checkout
  'checkout.back': { fr: 'Continuer mes achats', ar: 'مواصلة التسوق' },
  'checkout.eyebrow': { fr: 'SOUQHUB — COMMANDE', ar: 'سوق هب — الطلب' },
  'checkout.title_1': { fr: 'FINALISER', ar: 'إتمام' },
  'checkout.title_2': { fr: 'MA COMMANDE.', ar: 'الطلب.' },
  'checkout.empty': { fr: 'Votre panier est vide.', ar: 'سلتك فارغة.' },
  'checkout.address_title': { fr: 'ADRESSE DE LIVRAISON', ar: 'عنوان التوصيل' },
  'checkout.signin_prompt': { fr: 'Connectez-vous pour enregistrer et choisir une adresse.', ar: 'سجل الدخول لحفظ واختيار عنوان التوصيل.' },
  'checkout.signin_google': { fr: 'Se connecter avec Google', ar: 'تسجيل الدخول بجوجل' },
  'checkout.choose_address': { fr: 'Choisir une adresse', ar: 'اختر عنوانا' },
  'checkout.edit_address': { fr: 'Modifier cette adresse', ar: 'تعديل هذا العنوان' },
  'checkout.add_address': { fr: 'Ajouter une adresse', ar: 'إضافة عنوان' },
  'checkout.add_another_address': { fr: 'Ajouter une autre adresse', ar: 'إضافة عنوان آخر' },
  'checkout.cancel': { fr: 'Annuler', ar: 'إلغاء' },
  'checkout.full_name': { fr: 'Nom complet', ar: 'الاسم الكامل' },
  'checkout.phone': { fr: 'Téléphone', ar: 'رقم الهاتف' },
  'checkout.address_line': { fr: 'Adresse', ar: 'العنوان' },
  'checkout.city': { fr: 'Ville', ar: 'المدينة' },
  'checkout.postal_code': { fr: 'Code postal', ar: 'الرمز البريدي' },
  'checkout.optional': { fr: '(facultatif)', ar: '(اختياري)' },
  'checkout.save_address': { fr: 'Enregistrer l’adresse', ar: 'حفظ العنوان' },
  'checkout.saving': { fr: 'Enregistrement…', ar: 'جاري الحفظ…' },
  'checkout.items_by_seller': { fr: 'ARTICLES PAR VENDEUR', ar: 'المنتجات حسب البائع' },
  'checkout.edit_cart': { fr: 'Modifier le panier', ar: 'تعديل السلة' },
  'checkout.qty': { fr: 'Quantité', ar: 'الكمية' },
  'checkout.payment_title': { fr: 'MODE DE PAIEMENT', ar: 'طريقة الدفع' },
  'checkout.sandbox_badge': { fr: 'MODE SANDBOX ACTIF — CMI · PAYZONE', ar: 'وضع الاختبار Sandbox مفعل' },
  'checkout.method_card': { fr: 'Carte bancaire (CMI · Payzone Sandbox 3-D Secure)', ar: 'بطاقة بنكية (اختبار CMI · Payzone 3-D Secure)' },
  'checkout.method_card_desc': { fr: 'Paiement sécurisé avec séquestre 7 jours après livraison confirmée.', ar: 'دفع آمن مع حجز المبلغ في الضمان لمدة 7 أيام بعد تأكيد التوصيل.' },
  'checkout.method_cod': { fr: 'Paiement à la livraison (COD)', ar: 'الدفع عند الاستلام (COD)' },
  'checkout.method_cod_desc': { fr: 'Réglé au transporteur lors de la remise du colis.', ar: 'يؤدى للموزع عند تسليم الطلب.' },
  'checkout.payment_unavailable': { fr: 'Le paiement en ligne est temporairement indisponible.', ar: 'الدفع الإلكتروني غير متاح مؤقتا.' },
  'checkout.summary_title': { fr: 'RÉSUMÉ DE COMMANDE', ar: 'ملخص الطلب' },
  'checkout.items_count': { fr: 'Articles', ar: 'المنتجات' },
  'checkout.shipping': { fr: 'Livraison', ar: 'التوصيل' },
  'checkout.total': { fr: 'Total', ar: 'المجموع' },
  'checkout.to_confirm': { fr: 'À confirmer', ar: 'يؤكد لاحقا' },
  'checkout.place_order': { fr: 'Confirmer la commande', ar: 'تأكيد الطلب' },
  'checkout.processing': { fr: 'Création en cours…', ar: 'جاري المعالجة…' },
  'checkout.need_address': { fr: 'Sélectionnez ou ajoutez une adresse de livraison.', ar: 'يرجى اختيار أو إضافة عنوان توصيل.' },
  'checkout.3ds_title': { fr: 'VÉRIFICATION 3-D SECURE (SANDBOX)', ar: 'التحقق 3-D Secure (وضع الاختبار)' },
  'checkout.3ds_desc': { fr: 'Simulez l’authentification bancaire pour finaliser la capture en séquestre de votre commande multi-vendeurs.', ar: 'قم بمحاكاة المصادقة البنكية لإتمام حجز المبلغ في الضمان لطلبك متعدد البائعين.' },
  'checkout.3ds_authorize': { fr: 'Valider le paiement 3-D Secure', ar: 'تأكيد الدفع 3-D Secure' },
  'checkout.3ds_fail': { fr: 'Simuler un échec 3DS (libérer le stock)', ar: 'محاكاة فشل الدفع (تحرير المخزون)' },
  'checkout.confirmed_title': { fr: 'COMMANDE CONFIRMÉE.', ar: 'تم تأكيد الطلب.' },
  'checkout.confirmed_desc': { fr: 'Votre commande a été éclatée par vendeur et enregistrée.', ar: 'تم تقسيم طلبك حسب كل بائع وتسجيله بنجاح.' },
  'checkout.failed_msg': { fr: 'Paiement refusé en Sandbox : les réservations de stock ont été libérées.', ar: 'تم رفض الدفع في وضع الاختبار وتم تحرير المخزون المحجوز.' },
  'checkout.view_orders': { fr: 'Suivre mes commandes', ar: 'تتبع طلباتي' },

  // Seller Onboarding A1-A2
  'onb.eyebrow': { fr: 'SOUQHUB — ESPACE CRÉATEURS', ar: 'سوق هب — فضاء المبدعين' },
  'onb.hero_1': { fr: 'VOTRE', ar: 'متجرك.' },
  'onb.hero_2': { fr: 'BOUTIQUE.', ar: 'قصتك.' },
  'onb.hero_3': { fr: 'VOTRE HISTOIRE.', ar: 'نجاحك.' },
  'onb.hero_lead': { fr: 'Rejoignez une marketplace qui met en lumière les créateurs et leurs pièces.', ar: 'انضم إلى سوق رقمي يسلط الضوء على المبدعين وإبداعاتهم.' },
  'onb.index': { fr: '01 — ONBOARDING KYC SOUQHUB', ar: '01 — تسجيل والتحقق من البائع' },
  'onb.step_1': { fr: 'Identité', ar: 'الهوية' },
  'onb.step_2': { fr: 'Société', ar: 'الشركة' },
  'onb.step_3': { fr: 'RIB chiffré', ar: 'الحساب البنكي' },
  'onb.step_4': { fr: 'Justificatifs KYC', ar: 'وثائق التحقق' },
  'onb.step_5': { fr: 'Signature', ar: 'التوقيع الإلكتروني' },
  'onb.shop_name': { fr: 'Nom de la boutique', ar: 'اسم المتجر' },
  'onb.full_name': { fr: 'Nom complet du représentant légal', ar: 'الاسم الكامل للممثل القانوني' },
  'onb.cin': { fr: 'Numéro CIN (chiffré au repos)', ar: 'رقم البطاقة الوطنية (مشفر)' },
  'onb.phone': { fr: 'Téléphone professionnel', ar: 'رقم الهاتف المهني' },
  'onb.business_type': { fr: 'Statut juridique', ar: 'الصفة القانونية' },
  'onb.company_name': { fr: 'Raison sociale', ar: 'الاسم التجاري للشركة' },
  'onb.ice': { fr: 'Numéro ICE (15 chiffres)', ar: 'رقم التعريف الموحد للمقاولة (15 رقما)' },
  'onb.rc': { fr: 'Registre de commerce (RC)', ar: 'السجل التجاري' },
  'onb.business_address': { fr: 'Adresse du siège ou atelier', ar: 'عنوان المقر أو الورشة' },
  'onb.bank_name': { fr: 'Banque', ar: 'البنك' },
  'onb.bank_holder': { fr: 'Titulaire du compte', ar: 'صاحب الحساب البنكي' },
  'onb.rib': { fr: 'RIB marocain (24 chiffres — chiffré AES-256)', ar: 'رقم الحساب البنكي RIB (24 رقما — مشفر)' },
  'onb.rib_saved': { fr: 'RIB déjà enregistré et chiffré', ar: 'رقم الحساب البنكي مسجل ومشفر' },
  'onb.doc_cin': { fr: 'Pièce d’identité (CIN recto-verso, PDF ou image)', ar: 'نسخة البطاقة الوطنية (PDF أو صورة)' },
  'onb.doc_rib': { fr: 'Attestation de RIB bancaire (PDF ou image)', ar: 'شهادة الحساب البنكي RIB (PDF أو صورة)' },
  'onb.doc_rc': { fr: 'Registre de commerce ou carte auto-entrepreneur', ar: 'السجل التجاري أو بطاقة المقاول الذاتي' },
  'onb.uploaded': { fr: 'Téléversé', ar: 'تم الرفع' },
  'onb.upload_btn': { fr: 'Téléverser', ar: 'رفع الملف' },
  'onb.terms_title': { fr: 'Charte vendeur & Conditions marketplace SouqHub', ar: 'ميثاق البائع وشروط استخدام سوق هب' },
  'onb.terms_text': {
    fr: 'Je certifie l’exactitude des informations légales et bancaires fournies, j’accepte le mécanisme de séquestre J+7 après livraison confirmée, les barèmes de commission figés à la commande et la politique de traitement des retours et litiges SouqHub.',
    ar: 'أشهد بصحة جميع المعطيات القانونية والبنكية المقدمة، وأوافق على آلية الضمان لمدة 7 أيام بعد تأكيد التسليم، ونسب العمولة المثبتة عند الطلب، وسياسة معالجة الإرجاع والنزاعات الخاصة بسوق هب.',
  },
  'onb.terms_accept': { fr: 'J’ai lu et j’accepte les conditions vendeur SouqHub', ar: 'قرأت وأوافق على شروط البائع في سوق هب' },
  'onb.sign_name': { fr: 'Signature électronique (saisissez votre nom complet)', ar: 'التوقيع الإلكتروني (أدخل اسمك الكامل)' },
  'onb.save_draft': { fr: 'Sauvegarder et continuer', ar: 'حفظ ومتابعة' },
  'onb.back_step': { fr: 'Étape précédente', ar: 'الخطوة السابقة' },
  'onb.submit': { fr: 'Signer et soumettre le dossier', ar: 'توقيع وإرسال الملف' },
  'onb.history_title': { fr: 'Historique du dossier KYC', ar: 'سجل معالجة الملف' },
  'onb.resubmit_banner': { fr: 'Des compléments ont été demandés par un modérateur. Mettez à jour votre dossier puis soumettez-le à nouveau.', ar: 'طلب المشرف معلومات إضافية. يرجى تحديث ملفك وإعادة إرساله.' },

  // Workspace (Orders / Seller / Admin)
  'ws.refresh': { fr: 'Actualiser', ar: 'تحديث' },
  'ws.orders_title_1': { fr: 'VOS COMMANDES,', ar: 'طلباتك،' },
  'ws.orders_title_2': { fr: 'VOTRE SÉLECTION.', ar: 'اختياراتك.' },
  'ws.seller_title_1': { fr: 'VOTRE BOUTIQUE,', ar: 'متجرك،' },
  'ws.seller_title_2': { fr: 'VOTRE ESPACE.', ar: 'فضاؤك.' },
  'ws.admin_title_1': { fr: 'TABLEAU DE BORD,', ar: 'لوحة التحكم،' },
  'ws.admin_title_2': { fr: 'GESTION.', ar: 'الإدارة.' },
  'ws.orders_intro': { fr: 'Retrouvez vos commandes et suivez chaque vendeur séparément.', ar: 'تابع طلباتك وتتبع شحنة كل بائع على حدة.' },
  'ws.no_orders': { fr: 'Aucune commande pour le moment.', ar: 'لا توجد طلبات حاليا.' },
  'ws.order_no': { fr: 'COMMANDE N°', ar: 'طلب رقم' },
  'ws.sub_no': { fr: 'EXPÉDITION N°', ar: 'شحنة رقم' },
  'ws.placed_on': { fr: 'Passée le', ar: 'بتاريخ' },
  'ws.shipping_fee': { fr: 'Frais de livraison', ar: 'مصاريف التوصيل' },
  'ws.tracking': { fr: 'Suivi colis', ar: 'رقم التتبع' },
  'ws.pay_3ds_now': { fr: 'Valider le paiement 3DS (Sandbox)', ar: 'تأكيد الدفع 3DS (اختبار)' },
  'ws.cancel_sub': { fr: 'Annuler cette expédition', ar: 'إلغاء هذه الشحنة' },
  'ws.open_dispute': { fr: 'Signaler un problème', ar: 'فتح نزاع' },
  'ws.request_return': { fr: 'Demander un retour', ar: 'طلب إرجاع' },
  'ws.download_label': { fr: 'Télécharger étiquette retour', ar: 'تحميل ملصق الإرجاع' },
  'ws.return_qty': { fr: 'Qté retour', ar: 'كمية الإرجاع' },
  'ws.return_address_buyer': { fr: 'Adresse d’expédition pour un retour', ar: 'عنوان المرسل لإرجاع المنتج' },
  'ws.reason_label': { fr: 'Motif du retour ou du litige', ar: 'سبب الإرجاع أو النزاع' },
  'ws.sandbox_ship': { fr: 'Simuler expédition (Sandbox)', ar: 'محاكاة الشحن (Sandbox)' },
  'ws.sandbox_deliver': { fr: 'Simuler livraison (Sandbox)', ar: 'محاكاة التسليم (Sandbox)' },
  'ws.accept_order': { fr: 'Accepter la commande', ar: 'قبول الطلب' },
  'ws.prepare_order': { fr: 'Préparer la commande', ar: 'تجهيز الطلب' },
  'ws.accept_return': { fr: 'Accepter le retour', ar: 'قبول الإرجاع' },
  'ws.receive_refund': { fr: 'Réceptionner et rembourser', ar: 'استلام وإرجاع المبلغ' },
  'ws.admin_sellers': { fr: 'Demandes de nouveaux vendeurs', ar: 'طلبات البائعين الجدد' },
  'ws.admin_approve': { fr: 'Valider le vendeur', ar: 'قبول البائع' },
  'ws.admin_changes': { fr: 'Demander des précisions', ar: 'طلب توضيحات' },
  'ws.admin_reject': { fr: 'Refuser la demande', ar: 'رفض الطلب' },
  'ws.admin_reason_placeholder': { fr: 'Expliquez votre décision au vendeur (obligatoire pour refus ou demande d’info)…', ar: 'اشرح قرارك للبائع (إلزامي عند الرفض أو طلب توضيح)…' },
  'ws.admin_release_escrow': { fr: 'Payer les vendeurs (+7j après livraison)', ar: 'دفع مستحقات البائعين (+7 أيام بعد التسليم)' },
  'ws.admin_sandbox_release': { fr: 'Simuler le paiement vendeurs (Test)', ar: 'محاكاة دفع مستحقات البائعين (تجريبي)' },
  'ws.payout_processing': { fr: 'Traitement en cours…', ar: 'جاري التنفيذ…' },
  'ws.payout_released_one': { fr: 'paiement vendeur libéré.', ar: 'تم تحرير مستحق بائع واحد.' },
  'ws.payout_released_many': { fr: 'paiements vendeurs libérés.', ar: 'مستحقات بائعين تم تحريرها.' },
  'ws.payout_none': {
    fr: 'Aucune commande livrée en attente de paiement pour le moment.',
    ar: 'لا توجد أي طلبات مسلمة في انتظار الدفع حاليا.',
  },
  'ws.payout_how_to_test': {
    fr: 'Pour en créer une : passez une commande avec un compte acheteur, acceptez-la et marquez-la comme livrée depuis l’espace vendeur.',
    ar: 'لإنشاء واحدة: قم بإجراء طلب بحساب مشتري، ثم اقبله وحدد حالته كـ "تم التسليم" من فضاء البائع.',
  },
  'ws.payout_waiting_7d': {
    fr: 'commande(s) livrée(s) attendent encore le délai de 7 jours (utilisez le bouton Test pour simuler sans attendre).',
    ar: 'طلب(ات) مسلمة لا تزال تنتظر مرور 7 أيام (استخدم زر الاختبار للمحاكاة فورا).',
  },
  'ws.payout_blocked': {
    fr: 'commande(s) bloquée(s) par un litige ou un retour ouvert.',
    ar: 'طلب(ات) مجمدة بسبب نزاع أو إرجاع مفتوح.',
  },
  'ws.payout_error': { fr: 'Impossible d’exécuter le paiement vendeurs.', ar: 'تعذر تنفيذ دفع مستحقات البائعين.' },
  'ws.export_ledger_csv': { fr: 'Exporter le grand livre (CSV)', ar: 'تصدير دفتر الحسابات (CSV)' },
  'ws.tab_all': { fr: 'Vue complète', ar: 'عرض شامل' },
  'ws.tab_finance': { fr: 'Finances & Séquestre', ar: 'المالية والضمان' },
  'ws.tab_sellers': { fr: 'Demandes vendeurs', ar: 'طلبات البائعين' },
  'ws.tab_disputes': { fr: 'Litiges & Avis', ar: 'النزاعات والتقييمات' },
  'ws.team_title_1': { fr: 'Équipe', ar: 'فريق' },
  'ws.team_title_2': { fr: 'boutique.', ar: 'المتجر.' },
  'ws.team_email': { fr: 'Adresse e-mail Google du collaborateur', ar: 'بريد جوجل الإلكتروني للمعاون' },
  'ws.team_perm_catalog': { fr: 'Catalogue uniquement (produits, variantes, stocks)', ar: 'الكتالوج فقط (المنتجات، المخزون، التقييمات)' },
  'ws.team_perm_orders': { fr: 'Commandes uniquement (expéditions, retours, litiges)', ar: 'الطلبات فقط (الشحن، الإرجاع، النزاعات)' },
  'ws.team_add': { fr: 'Ajouter le collaborateur', ar: 'إضافة معاون' },
  'ws.team_remove': { fr: 'Retirer', ar: 'إزالة' },
  'ws.team_empty': { fr: 'Aucun collaborateur ajouté à votre boutique.', ar: 'لا يوجد معاونون مضافون لمتجرك حاليا.' },
  'ws.admin_disputes': { fr: 'Litiges clients à traiter', ar: 'نزاعات العملاء للمراجعة' },
  'ws.no_disputes': { fr: 'Aucun litige en attente.', ar: 'لا توجد نزاعات حاليا.' },
  'ws.dispute_no': { fr: 'Litige n°', ar: 'نزاع رقم' },
  'ws.refund_buyer': { fr: 'Rembourser le client', ar: 'تعويض المشتري' },
  'ws.release_seller': { fr: 'Maintenir le paiement au vendeur', ar: 'تحويل المبلغ للبائع' },
  'ws.metric_debits': { fr: 'Total encaissé (Débits)', ar: 'إجمالي المداخيل (المدين)' },
  'ws.metric_credits': { fr: 'Total distribué (Crédits)', ar: 'إجمالي المصاريف (الدائن)' },
  'ws.metric_disputes': { fr: 'Litiges en cours', ar: 'النزاعات المفتوحة' },
  'ws.dossier_no': { fr: 'DOSSIER VENDEUR N°', ar: 'ملف البائع رقم' },
  'ws.dossier_signed_by': { fr: 'Signé par', ar: 'موقع من طرف' },
  'ws.dossier_event_signed': { fr: 'Dossier envoyé et signé électroniquement', ar: 'تم إرسال الملف وتوقيعه إلكترونيا' },
  'ws.dossier_view_sig': { fr: 'Voir l’empreinte de signature', ar: 'عرض بصمة التوقيع' },
  'ws.label_identity': { fr: 'Responsable', ar: 'المسؤول' },
  'ws.label_company': { fr: 'Entreprise', ar: 'الشركة' },
  'ws.label_bank': { fr: 'Compte bancaire (RIB)', ar: 'الحساب البنكي' },
  'ws.label_contract': { fr: 'Contrat vendeur', ar: 'عقد البائع' },
  'ws.doc_identity_card': { fr: 'Pièce d’identité (CIN)', ar: 'بطاقة الهوية' },
  'ws.doc_rib_certificate': { fr: 'Attestation bancaire (RIB)', ar: 'شهادة الحساب البنكي' },
  'ws.doc_business_registration': { fr: 'Registre de commerce', ar: 'السجل التجاري' },
  'ws.doc_other': { fr: 'Autre justificatif', ar: 'وثيقة أخرى' },
  'ws.not_provided': { fr: 'Non renseigné', ar: 'غير محدد' },
  'ws.unsigned': { fr: 'Non signé', ar: 'غير موقع' },
  'reviews.moderation_title_1': { fr: 'Avis', ar: 'التقييمات' },
  'reviews.moderation_title_2': { fr: 'signalés.', ar: 'المبلغ عنها.' },
  'reviews.no_reports': { fr: 'Aucun avis signalé pour le moment.', ar: 'لا توجد تقييمات مبلغ عنها حاليا.' },
  'reviews.hide': { fr: 'Masquer cet avis', ar: 'إخفاء هذا التقييم' },
  'reviews.dismiss': { fr: 'Conserver l’avis', ar: 'الإبقاء على التقييم' },

  // Strict RBAC messages
  'rbac.restricted_title': { fr: 'Espace réservé.', ar: 'مساحة مخصصة.' },
  'rbac.admin_only': { fr: 'Cet espace est réservé aux opérateurs du Back office.', ar: 'هذه المساحة مخصصة لمشغلي لوحة الإدارة فقط.' },
  'rbac.seller_only': { fr: 'Cet espace est réservé aux vendeurs approuvés.', ar: 'هذه المساحة مخصصة للبائعين المعتمدين فقط.' },
  'rbac.buyer_only': { fr: 'Cet espace est réservé aux comptes acheteurs.', ar: 'هذه المساحة مخصصة لحسابات المشترين فقط.' },
  'rbac.go_backoffice': { fr: 'Accéder au Back office', ar: 'الذهاب إلى لوحة الإدارة' },
  'rbac.go_seller': { fr: 'Accéder à mon espace vendeur', ar: 'الذهاب إلى فضاء البائع' },
  'rbac.go_home': { fr: 'Retour à l’accueil', ar: 'العودة إلى الرئيسية' },
};

const statusTranslations: Record<string, { fr: string; ar: string }> = {
  draft: { fr: 'Brouillon', ar: 'مسودة' },
  pending: { fr: 'En attente de validation', ar: 'قيد المراجعة' },
  changes_requested: { fr: 'Compléments demandés', ar: 'مطلوب استكمال الملف' },
  approved: { fr: 'Approuvé', ar: 'مقبول' },
  rejected: { fr: 'Refusé', ar: 'مرفوض' },
  pending_payment: { fr: 'Paiement en attente', ar: 'في انتظار الدفع' },
  confirmed: { fr: 'Confirmée', ar: 'مؤكد' },
  accepted: { fr: 'Acceptée', ar: 'مقبول من البائع' },
  preparing: { fr: 'En préparation', ar: 'قيد التحضير' },
  shipped: { fr: 'Expédiée', ar: 'تم الشحن' },
  delivered: { fr: 'Livrée', ar: 'تم التسليم' },
  completed: { fr: 'Terminée', ar: 'مكتمل' },
  cancelled: { fr: 'Annulée', ar: 'ملغى' },
  partially_cancelled: { fr: 'Partiellement annulée', ar: 'ملغى جزئيا' },
  partially_completed: { fr: 'Partiellement terminée', ar: 'مكتمل جزئيا' },
  partially_delivered: { fr: 'Partiellement livrée', ar: 'مسلم جزئيا' },
  partially_shipped: { fr: 'Partiellement expédiée', ar: 'مشحون جزئيا' },
  processing: { fr: 'En cours', ar: 'قيد المعالجة' },
  requested: { fr: 'Demandé', ar: 'مطلوب' },
  refunded: { fr: 'Remboursé', ar: 'تم رد المبلغ' },
  open: { fr: 'Ouvert', ar: 'مفتوح' },
  resolved: { fr: 'Résolu', ar: 'تم الحل' },
};

type I18nContextValue = {
  lang: Lang;
  setLang: (lang: Lang) => void;
  currency: CurrencyCode;
  setCurrency: (currency: CurrencyCode) => void;
  t: (key: string) => string;
  money: (centimes: number) => string;
  statusLabel: (status: string) => string;
  formatDate: (iso: string) => string;
};

const I18nContext = createContext<I18nContextValue | null>(null);

export function I18nProvider({ children }: { children: React.ReactNode }) {
  const [lang, setLangState] = useState<Lang>(() => {
    const saved = localStorage.getItem('souqhub_lang');
    return saved === 'ar' ? 'ar' : 'fr';
  });
  const [currency, setCurrency] = useState<CurrencyCode>('MAD');

  useEffect(() => {
    localStorage.setItem('souqhub_lang', lang);
    document.documentElement.lang = lang;
    document.documentElement.dir = lang === 'ar' ? 'rtl' : 'ltr';
  }, [lang]);

  const value = useMemo<I18nContextValue>(() => {
    const t = (key: string) => dictionary[key]?.[lang] ?? key;
    const money = (centimes: number) => {
      const cfg = CURRENCIES[currency];
      const converted = (centimes / 100) * cfg.rateFromMad;
      const unit = lang === 'ar' ? cfg.labelAr : cfg.labelFr;
      return `${converted.toFixed(2)} ${unit}`;
    };
    const statusLabel = (status: string) => statusTranslations[status]?.[lang] ?? status.replaceAll('_', ' ');
    const formatDate = (iso: string) =>
      new Date(iso).toLocaleDateString(lang === 'ar' ? 'ar-MA' : 'fr-MA', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
      });

    return {
      lang,
      setLang: setLangState,
      currency,
      setCurrency,
      t,
      money,
      statusLabel,
      formatDate,
    };
  }, [lang, currency]);

  return <I18nContext.Provider value={value}>{children}</I18nContext.Provider>;
}

export function useI18n(): I18nContextValue {
  const ctx = useContext(I18nContext);
  if (!ctx) throw new Error('useI18n must be used inside I18nProvider');
  return ctx;
}
