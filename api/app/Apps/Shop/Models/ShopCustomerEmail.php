<?php

/**
 * @file app/Apps/Shop/Models/ShopCustomerEmail.php
 * @path Another e-mail of a customer (CustomerMerge).
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description ShopCustomer
 */

namespace App\Apps\Shop\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $customer_id Customer.
 * @property string $email E-mail in lower case, unique.
 */
class ShopCustomerEmail extends Model
{
    /** @var string */
    protected $table = 'shop_customer_emails';

    /** @var array<int, string> */
    protected $fillable = ['customer_id', 'email'];
}
