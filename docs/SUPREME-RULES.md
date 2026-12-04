# Supreme rules (check every deploy against this list)
1. eBay-level clean. One theme. brand.css tokens only (--sa-b-*): no new colours, radii, shadows or fonts.
2. No table lines or boxed borders in info blocks. Spacing only.
3. No country names in site copy. No visible WhatsApp number (wa.me links with prefilled text only).
4. Fitment: same exact make, model and overlapping years only. Complementary parts only. Hide a row instead of padding it.
5. Product photos blend into the background. Real photos only, no AI images, no disclaimers on imagery or email.
6. Videos hosted on Supreme, never a YouTube embed.
7. Prices unchanged from source. Price changes only on Calvin's explicit yes.
8. Free tools only. No spend without Calvin's OK. Gemini free tier, key only in DB option, catalog text only.
9. SM_Recommend scoring untouched; presentation filters only.
10. Deploy: git push to main, then tools/deploy.sh. Site never down. After every deploy curl a product page (and home, category) for 200.
11. Screenshots of every step, phone and desktop, pixel-inspected. Label live vs unproven.
12. Never echo the 76504 order-pay key.
