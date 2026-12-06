// Builds docs/catalogue/starter-products.csv: popular Indian packaged products for the ready catalogue
// (docs/prompts/catalogue-templates.md, T2). Run: node docs/catalogue/make-starter-csv.js
//
// Facts only: brand, product name, common pack sizes, category. Deliberately NO barcodes (they must be scanned from
// real packs), NO MRPs (they change), and NO photos (use your own). Pack sizes are the common ones in the Indian market;
// brands change grammage often, so the team checks each against the real pack before approving.
const fs = require('fs');
const path = require('path');

// [category, sub_category, product_type, brand, product_name, sizes, food_mark]
// sizes: "50 g|90 g" (net quantity + unit). food_mark: veg / non_veg / egg / '' (= not food, or check the pack)
const V = 'veg';
const products = [
  // ---------- Snacks & Biscuits: chips and namkeen ----------
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', "Lay's", "Classic Salted Potato Chips", '50 g|90 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', "Lay's", "India's Magic Masala Potato Chips", '50 g|90 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', "Lay's", 'American Style Cream & Onion Potato Chips', '50 g|90 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Kurkure', 'Masala Munch', '75 g|90 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Kurkure', 'Chilli Chatka', '75 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Bingo!', 'Mad Angles Achaari Masti', '66 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Bingo!', 'Tedhe Medhe Masala Tadka', '80 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Uncle Chipps', 'Spicy Treat Potato Chips', '55 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Balaji', 'Simply Salted Wafers', '45 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', "Haldiram's", 'Aloo Bhujia', '200 g|400 g|1 kg', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', "Haldiram's", 'Moong Dal', '200 g|400 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', "Haldiram's", 'Navrattan Mix', '200 g|400 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', "Haldiram's", 'Khatta Meetha', '200 g|400 g', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Bikaji', 'Bikaneri Bhujia', '200 g|400 g|1 kg', V],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Pringles', 'Original Potato Crisps', '107 g', ''],
  ['Snacks & Biscuits', 'Chips & Namkeen', 'Chips & Namkeen', 'Act II', 'Classic Salted Popcorn (Ready to Cook)', '70 g', V],

  // ---------- Snacks & Biscuits: biscuits ----------
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Parle', 'Parle-G Gold Biscuits', '100 g|500 g|1 kg', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Parle', 'Hide & Seek Chocolate Chip Cookies', '100 g|200 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Parle', 'Monaco Classic Salted Crackers', '75 g|200 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Parle', 'Krackjack Sweet & Salty Crackers', '200 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Britannia', 'Good Day Cashew Cookies', '100 g|200 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Britannia', 'Marie Gold Biscuits', '250 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Britannia', 'Bourbon Chocolate Cream Biscuits', '120 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Britannia', 'NutriChoice Digestive Biscuits', '250 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Britannia', '50-50 Sweet & Salty Biscuits', '120 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Sunfeast', 'Dark Fantasy Choco Fills', '75 g|300 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Sunfeast', "Mom's Magic Cashew & Almond Cookies", '75 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Oreo', 'Chocolate Cream Biscuits', '120 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', "McVitie's", 'Digestive Biscuits', '250 g', V],
  ['Snacks & Biscuits', 'Biscuits & Cookies', 'Biscuits & Cookies', 'Unibic', 'Choco Chip Cookies', '75 g', V],

  // ---------- Chocolates & Sweets (new product type) ----------
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Cadbury', 'Dairy Milk Chocolate', '13 g|50 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Cadbury', 'Dairy Milk Silk Chocolate', '60 g|150 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Cadbury', '5 Star Chocolate Bar', '40 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Cadbury', 'Perk Chocolate Wafer', '13 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Cadbury', 'Gems Chocolate Buttons', '17.8 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Cadbury', 'Bournville Rich Cocoa Dark Chocolate', '80 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Cadbury', 'Celebrations Assorted Chocolates Gift Pack', '1 pack', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Nestlé', 'KitKat 4 Finger Wafer Bar', '37.3 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Nestlé', 'Munch Chocolate Wafer', '17 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Nestlé', 'Milkybar White Chocolate', '12.5 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Amul', 'Dark Chocolate', '150 g', V],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Ferrero Rocher', 'Hazelnut Chocolates (3 pieces)', '37.5 g', ''],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', 'Snickers', 'Peanut Chocolate Bar', '50 g', ''],
  ['Snacks & Biscuits', 'Chocolates & Sweets', 'Chocolates & Sweets', "Haldiram's", 'Soan Papdi', '250 g|500 g', V],

  // ---------- Drinks ----------
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Coca-Cola', 'Coca-Cola Soft Drink', '750 ml|2.25 l', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Thums Up', 'Thums Up Soft Drink', '750 ml|2.25 l', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Sprite', 'Sprite Lime Soft Drink', '750 ml|2.25 l', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Limca', 'Limca Soft Drink', '750 ml', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Fanta', 'Fanta Orange Soft Drink', '750 ml', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Pepsi', 'Pepsi Soft Drink', '750 ml|2.25 l', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Mountain Dew', 'Mountain Dew Soft Drink', '750 ml|2.25 l', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', '7UP', '7UP Lemon Lime Soft Drink', '750 ml', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Red Bull', 'Energy Drink', '250 ml', V],
  ['Drinks & Juices', 'Soft Drinks', 'Soft Drinks', 'Sting', 'Energy Drink', '250 ml', V],
  ['Drinks & Juices', 'Juices', 'Fruit Juices', 'Frooti', 'Mango Drink', '200 ml|600 ml|1.2 l', V],
  ['Drinks & Juices', 'Juices', 'Fruit Juices', 'Maaza', 'Mango Drink', '600 ml|1.2 l', V],
  ['Drinks & Juices', 'Juices', 'Fruit Juices', 'Slice', 'Mango Drink', '600 ml|1.2 l', V],
  ['Drinks & Juices', 'Juices', 'Fruit Juices', 'Real', 'Fruit Power Mixed Fruit Juice', '1 l', V],
  ['Drinks & Juices', 'Juices', 'Fruit Juices', 'Tropicana', '100% Orange Juice', '1 l', V],
  ['Drinks & Juices', 'Juices', 'Fruit Juices', 'Paper Boat', 'Aamras', '250 ml', V],

  // ---------- Tea, Coffee & Health Drinks (new product type) ----------
  ['Tea, Coffee & Health Drinks', 'Tea', 'Tea, Coffee & Health Drinks', 'Tata Tea', 'Premium Tea', '250 g|500 g|1 kg', V],
  ['Tea, Coffee & Health Drinks', 'Tea', 'Tea, Coffee & Health Drinks', 'Brooke Bond', 'Red Label Tea', '250 g|500 g|1 kg', V],
  ['Tea, Coffee & Health Drinks', 'Tea', 'Tea, Coffee & Health Drinks', 'Brooke Bond', 'Taj Mahal Tea', '250 g|500 g', V],
  ['Tea, Coffee & Health Drinks', 'Tea', 'Tea, Coffee & Health Drinks', 'Wagh Bakri', 'Premium Leaf Tea', '250 g|500 g', V],
  ['Tea, Coffee & Health Drinks', 'Tea', 'Tea, Coffee & Health Drinks', 'Tetley', 'Green Tea Bags', '25 count', V],
  ['Tea, Coffee & Health Drinks', 'Coffee', 'Tea, Coffee & Health Drinks', 'Nescafé', 'Classic Instant Coffee', '50 g|100 g', V],
  ['Tea, Coffee & Health Drinks', 'Coffee', 'Tea, Coffee & Health Drinks', 'Bru', 'Instant Coffee', '50 g|100 g', V],
  ['Tea, Coffee & Health Drinks', 'Health Drinks', 'Tea, Coffee & Health Drinks', 'Cadbury', 'Bournvita Health Drink', '500 g|1 kg', V],
  ['Tea, Coffee & Health Drinks', 'Health Drinks', 'Tea, Coffee & Health Drinks', 'Horlicks', 'Classic Malt Health Drink', '500 g|1 kg', V],
  ['Tea, Coffee & Health Drinks', 'Health Drinks', 'Tea, Coffee & Health Drinks', 'Complan', 'Royale Chocolate Nutrition Drink', '500 g', V],

  // ---------- Instant food & breakfast (new product type) ----------
  ['Instant Food & Breakfast', 'Noodles & Pasta', 'Instant Food & Breakfast', 'Maggi', '2-Minute Masala Noodles', '70 g|280 g|560 g', V],
  ['Instant Food & Breakfast', 'Noodles & Pasta', 'Instant Food & Breakfast', 'Sunfeast YiPPee!', 'Magic Masala Noodles', '60 g|240 g', V],
  ['Instant Food & Breakfast', 'Noodles & Pasta', 'Instant Food & Breakfast', "Ching's Secret", 'Schezwan Instant Noodles', '60 g|240 g', V],
  ['Instant Food & Breakfast', 'Noodles & Pasta', 'Instant Food & Breakfast', 'Top Ramen', 'Curry Noodles', '70 g', V],
  ['Instant Food & Breakfast', 'Soups & Ready Meals', 'Instant Food & Breakfast', 'Knorr', 'Hot & Sour Veg Soup', '43 g', V],
  ['Instant Food & Breakfast', 'Soups & Ready Meals', 'Instant Food & Breakfast', 'MTR', 'Ready to Eat Rajma Masala', '300 g', V],
  ['Instant Food & Breakfast', 'Soups & Ready Meals', 'Instant Food & Breakfast', 'MTR', 'Rava Idli Mix', '500 g', V],
  ['Instant Food & Breakfast', 'Breakfast Cereals', 'Instant Food & Breakfast', "Kellogg's", 'Corn Flakes Original', '250 g|475 g', V],
  ['Instant Food & Breakfast', 'Breakfast Cereals', 'Instant Food & Breakfast', "Kellogg's", 'Chocos', '250 g', V],
  ['Instant Food & Breakfast', 'Breakfast Cereals', 'Instant Food & Breakfast', 'Quaker', 'Oats', '1 kg', V],
  ['Instant Food & Breakfast', 'Breakfast Cereals', 'Instant Food & Breakfast', 'Saffola', 'Masala Oats Classic Masala', '39 g|500 g', V],

  // ---------- Dairy, bread & eggs ----------
  ['Dairy, Bread & Eggs', 'Milk & Curd', 'Milk', 'Amul', 'Taaza Toned Milk', '500 ml|1 l', V],
  ['Dairy, Bread & Eggs', 'Milk & Curd', 'Milk', 'Amul', 'Gold Full Cream Milk', '500 ml|1 l', V],
  ['Dairy, Bread & Eggs', 'Milk & Curd', 'Milk', 'Mother Dairy', 'Toned Milk', '500 ml|1 l', V],
  ['Dairy, Bread & Eggs', 'Milk & Curd', 'Curd & Yogurt', 'Amul', 'Masti Dahi', '400 g|1 kg', V],
  ['Dairy, Bread & Eggs', 'Milk & Curd', 'Curd & Yogurt', 'Mother Dairy', 'Classic Dahi', '400 g', V],
  ['Dairy, Bread & Eggs', 'Milk & Curd', 'Curd & Yogurt', 'Epigamia', 'Greek Yogurt Strawberry', '90 g', V],
  ['Dairy, Bread & Eggs', 'Butter, Cheese & Paneer', 'Butter & Cheese', 'Amul', 'Pasteurised Butter', '100 g|500 g', V],
  ['Dairy, Bread & Eggs', 'Butter, Cheese & Paneer', 'Butter & Cheese', 'Amul', 'Cheese Slices', '200 g', V],
  ['Dairy, Bread & Eggs', 'Butter, Cheese & Paneer', 'Butter & Cheese', 'Amul', 'Fresh Paneer', '200 g', V],
  ['Dairy, Bread & Eggs', 'Butter, Cheese & Paneer', 'Butter & Cheese', 'Amul', 'Fresh Cream', '250 ml', V],
  ['Dairy, Bread & Eggs', 'Butter, Cheese & Paneer', 'Butter & Cheese', 'Britannia', 'Cheese Slices', '200 g', V],
  ['Dairy, Bread & Eggs', 'Bread & Eggs', 'Bread', 'Britannia', 'Brown Bread', '400 g', V],
  ['Dairy, Bread & Eggs', 'Bread & Eggs', 'Bread', 'Britannia', '100% Whole Wheat Bread', '450 g', V],
  ['Dairy, Bread & Eggs', 'Bread & Eggs', 'Bread', 'Harvest Gold', 'White Bread', '400 g', V],

  // ---------- Atta, rice, dal & oil ----------
  ['Atta, Rice, Dal & Oil', 'Atta & Rice', 'Atta & Flours', 'Aashirvaad', 'Shudh Chakki Atta', '5 kg|10 kg', V],
  ['Atta, Rice, Dal & Oil', 'Atta & Rice', 'Atta & Flours', 'Pillsbury', 'Chakki Fresh Atta', '5 kg', V],
  ['Atta, Rice, Dal & Oil', 'Atta & Rice', 'Atta & Flours', 'Fortune', 'Chakki Fresh Atta', '5 kg', V],
  ['Atta, Rice, Dal & Oil', 'Atta & Rice', 'Atta & Flours', 'Rajdhani', 'Besan', '500 g|1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Atta & Rice', 'Rice', 'India Gate', 'Basmati Rice Classic', '1 kg|5 kg', V],
  ['Atta, Rice, Dal & Oil', 'Atta & Rice', 'Rice', 'Daawat', 'Rozana Super Basmati Rice', '1 kg|5 kg', V],
  ['Atta, Rice, Dal & Oil', 'Atta & Rice', 'Rice', 'Fortune', 'Biryani Special Basmati Rice', '1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Dal & Pulses', 'Dal & Pulses', 'Tata Sampann', 'Unpolished Toor Dal', '500 g|1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Dal & Pulses', 'Dal & Pulses', 'Tata Sampann', 'Unpolished Moong Dal', '500 g|1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Dal & Pulses', 'Dal & Pulses', 'Tata Sampann', 'Unpolished Chana Dal', '500 g|1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Dal & Pulses', 'Dal & Pulses', 'Tata Sampann', 'Unpolished Masoor Dal', '500 g|1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Oil & Ghee', 'Edible Oils', 'Fortune', 'Sunlite Refined Sunflower Oil', '1 l|5 l', V],
  ['Atta, Rice, Dal & Oil', 'Oil & Ghee', 'Edible Oils', 'Fortune', 'Kachi Ghani Pure Mustard Oil', '1 l|5 l', V],
  ['Atta, Rice, Dal & Oil', 'Oil & Ghee', 'Edible Oils', 'Saffola', 'Gold Refined Cooking Oil', '1 l|5 l', V],
  ['Atta, Rice, Dal & Oil', 'Oil & Ghee', 'Edible Oils', 'Dhara', 'Kachi Ghani Mustard Oil', '1 l', V],
  ['Atta, Rice, Dal & Oil', 'Oil & Ghee', 'Edible Oils', 'Amul', 'Pure Ghee', '500 ml|1 l', V],
  ['Atta, Rice, Dal & Oil', 'Oil & Ghee', 'Edible Oils', 'Patanjali', 'Cow Ghee', '500 ml|1 l', V],

  // ---------- Salt, sugar & spices (new product type) ----------
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'Tata', 'Salt (Iodised)', '1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'Aashirvaad', 'Iodised Salt', '1 kg', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'Madhur', 'Pure Sugar', '1 kg|5 kg', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'Everest', 'Garam Masala', '100 g', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'Everest', 'Kashmirilal Chilli Powder', '100 g', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'Everest', 'Turmeric Powder', '100 g|200 g', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'MDH', 'Chana Masala', '100 g', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'MDH', 'Kitchen King Masala', '100 g', V],
  ['Atta, Rice, Dal & Oil', 'Salt, Sugar & Spices', 'Salt, Sugar & Spices', 'Catch', 'Coriander Powder', '100 g', V],

  // ---------- Sauces & spreads (new product type) ----------
  ['Instant Food & Breakfast', 'Sauces & Spreads', 'Sauces & Spreads', 'Kissan', 'Fresh Tomato Ketchup', '500 g|950 g', V],
  ['Instant Food & Breakfast', 'Sauces & Spreads', 'Sauces & Spreads', 'Kissan', 'Mixed Fruit Jam', '500 g', V],
  ['Instant Food & Breakfast', 'Sauces & Spreads', 'Sauces & Spreads', 'Maggi', 'Hot & Sweet Tomato Chilli Sauce', '500 g', V],
  ['Instant Food & Breakfast', 'Sauces & Spreads', 'Sauces & Spreads', 'Veeba', 'Eggless Mayonnaise', '250 g', V],
  ['Instant Food & Breakfast', 'Sauces & Spreads', 'Sauces & Spreads', 'Dr. Oetker FunFoods', 'Veg Mayonnaise', '275 g', V],
  ['Instant Food & Breakfast', 'Sauces & Spreads', 'Sauces & Spreads', 'Nutella', 'Hazelnut Spread with Cocoa', '350 g', V],
  ['Instant Food & Breakfast', 'Sauces & Spreads', 'Sauces & Spreads', 'Sundrop', 'Peanut Butter Creamy', '462 g', V],

  // ---------- Cleaning & household ----------
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Surf Excel', 'Easy Wash Detergent Powder', '1 kg', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Ariel', 'Matic Top Load Detergent Powder', '1 kg', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Tide', 'Plus Double Power Detergent Powder', '1 kg', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Rin', 'Detergent Bar', '250 g', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Vim', 'Dishwash Liquid Gel Lemon', '500 ml', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Vim', 'Dishwash Bar', '300 g', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Harpic', 'Power Plus Toilet Cleaner Original', '500 ml|1 l', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Lizol', 'Disinfectant Floor Cleaner Citrus', '500 ml|975 ml', ''],
  ['Cleaning & Household', 'Cleaners', 'Cleaners & Detergents', 'Colin', 'Glass & Surface Cleaner', '500 ml', ''],
  ['Cleaning & Household', 'Tissues & Foils', 'Tissues & Kitchen Rolls', 'Origami', 'Kitchen Towel Rolls', '2 count', ''],

  // ---------- Personal care (new product type) ----------
  ['Personal Care', 'Bath & Body', 'Personal Care', 'Dove', 'Cream Beauty Bathing Bar', '100 g', ''],
  ['Personal Care', 'Bath & Body', 'Personal Care', 'Lux', 'Soft Glow Soap', '100 g', ''],
  ['Personal Care', 'Bath & Body', 'Personal Care', 'Lifebuoy', 'Total 10 Germ Protection Soap', '100 g', ''],
  ['Personal Care', 'Bath & Body', 'Personal Care', 'Dettol', 'Original Soap', '75 g', ''],
  ['Personal Care', 'Bath & Body', 'Personal Care', 'Dettol', 'Original Liquid Handwash Refill', '175 ml', ''],
  ['Personal Care', 'Oral Care', 'Personal Care', 'Colgate', 'Strong Teeth Toothpaste', '100 g|200 g', ''],
  ['Personal Care', 'Oral Care', 'Personal Care', 'Pepsodent', 'Germicheck Toothpaste', '150 g', ''],
  ['Personal Care', 'Oral Care', 'Personal Care', 'Close Up', 'Red Hot Gel Toothpaste', '150 g', ''],
  ['Personal Care', 'Hair Care', 'Personal Care', 'Clinic Plus', 'Strong & Long Shampoo', '175 ml|340 ml', ''],
  ['Personal Care', 'Hair Care', 'Personal Care', 'Head & Shoulders', 'Anti-Dandruff Shampoo', '180 ml', ''],
  ['Personal Care', 'Hair Care', 'Personal Care', 'Parachute', '100% Pure Coconut Oil', '250 ml|500 ml', ''],
  ['Personal Care', 'Skin Care', 'Personal Care', 'Nivea', 'Crème', '100 ml', ''],
  ['Personal Care', 'Skin Care', 'Personal Care', 'Vaseline', 'Intensive Care Deep Moisture Body Lotion', '200 ml', ''],
  ['Personal Care', 'Shaving', 'Personal Care', 'Gillette', 'Guard Razor', '1 count', ''],
];

const existingTypes = new Set([
  'Fresh Vegetables', 'Fresh Fruits', 'Milk', 'Curd & Yogurt', 'Butter & Cheese', 'Bread', 'Eggs', 'Chips & Namkeen',
  'Biscuits & Cookies', 'Fruit Juices', 'Soft Drinks', 'Atta & Flours', 'Rice', 'Dal & Pulses', 'Edible Oils',
  'Cleaners & Detergents', 'Tissues & Kitchen Rolls', 'Learning Toys', 'Lamps & Night Lights',
]);

const header = [
  'category', 'sub_category', 'product_type', 'product_type_exists', 'brand', 'product_name', 'size_label',
  'net_quantity', 'unit', 'food_mark', 'barcode', 'mrp', 'image_url', 'image_source', 'open_food_facts_search', 'notes',
];

const csv = (v) => {
  const s = String(v ?? '');
  return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
};

const rows = [header];
const seen = new Set();
for (const [category, sub, type, brand, name, sizes, mark] of products) {
  for (const size of sizes.split('|')) {
    const m = size.trim().match(/^([\d.]+)\s*(g|kg|ml|l|pack|count)$/);
    if (!m) throw new Error(`Bad size "${size}" for ${brand} ${name}`);
    const key = `${brand}|${name}|${size}`.toLowerCase();
    if (seen.has(key)) throw new Error(`Duplicate row ${key}`);
    seen.add(key);
    const search = `https://world.openfoodfacts.org/cgi/search.pl?search_terms=${encodeURIComponent(`${brand} ${name}`)}&search_simple=1&action=process`;
    rows.push([
      category, sub, type, existingTypes.has(type) ? 'yes' : 'no - create first', brand, name, size.trim(),
      m[1], m[2], mark, '', '', '', '', search,
      mark === '' && !['Cleaning & Household', 'Personal Care'].includes(category) ? 'Check the veg mark on the pack' : '',
    ]);
  }
}

const out = path.join(__dirname, 'starter-products.csv');
fs.writeFileSync(out, '﻿' + rows.map((r) => r.map(csv).join(',')).join('\r\n') + '\r\n');
const missing = [...new Set(products.map((p) => p[2]).filter((t) => !existingTypes.has(t)))];
console.log(`${rows.length - 1} rows (${products.length} products) -> ${out}`);
console.log('New product types to create first:', missing.join(', '));
