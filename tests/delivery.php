<?php
// php tests/manager.php /path/to/upload --delivery
require "$core/extension/opencart/catalog/model/shipping/flat.php";
require "$core/extension/opencart/catalog/model/payment/cod.php";
class DeliveryStore extends Store {
	public array $order = [];
	public int $zone = 0;
	public function getExtensionsByType($type) {
		return array_map(fn($code)=>['extension'=>'opencart','code'=>$code],match ($type) {
			'shipping'=>['flat'],'payment'=>['cod'],default=>['sub_total','total','shipping','tax']
		});
	}
	public function model($route) {
		global $r;
		return match($route) {
			'extension/opencart/shipping/flat'=>new \Opencart\Catalog\Model\Extension\Opencart\Shipping\Flat($r),
			'extension/opencart/payment/cod'=>new \Opencart\Catalog\Model\Extension\Opencart\Payment\COD($r),
			default=>$this
		};
	}
	public function getProduct($id) { return parent::getProduct($id)+['shipping'=>1,'weight'=>1,'weight_class_id'=>1]; }
	public function getCountry($id) { return $id===1 ? ['country_id'=>1,'name'=>'Demo','status'=>1,'postcode_required'=>1] : []; }
	public function getCountries() { return [$this->getCountry(1)]; }
	public function getZonesByCountryId($id) { return [['zone_id'=>2,'name'=>'North'],['zone_id'=>3,'name'=>'South']]; }
	public function convert($n) { return $n; }
	public function clear() {}
	public function setShippingAddress($country,$zone) { $this->zone=$zone; }
	public function setPaymentAddress($country,$zone) {}
	public function setStoreAddress($country,$zone) {}
	public function getGeoZone($geo,$country,$zone) { return $zone===2; }
	public function getRates($cost,$id) { return $id && $this->zone===2 ? [['amount'=>$cost/10,'name'=>'VAT','type'=>'P']] : []; }
	public function language($route) {}
	public function addOrder($order) { $this->order=$order; return 42; }
}
$s = new DeliveryStore();
foreach (['session','load','factory','db','customer','model_setting_setting','model_setting_extension','model_catalog_product','model_localisation_country',
	'model_localisation_zone','model_localisation_geo_zone','tax','weight','cart','model_checkout_order'] as $key) $r->set($key,$s);
foreach (['config_language'=>'en-gb','shipping_flat_status'=>1,'shipping_flat_cost'=>5,'shipping_flat_tax_class_id'=>1,
	'total_shipping_status'=>1,'total_tax_status'=>1,'payment_cod_status'=>1] as $key=>$value) $config->set($key,$value);
$s->settings['module_quick_order_sales']=['delivery'=>1];
$lang->set('heading_title','COD');
$lang->set('text_description','Flat');
$post = ['quick_order_token'=>$model->form(1)['token'],'name'=>'QA','telephone'=>$s->getTelephone(),'agree'=>'1','product_id'=>1,'quantity'=>2,
	'delivery'=>['country_id'=>'1','zone_id'=>'2','city'=>'Test','address_1'=>'Demo','postcode'=>'123','shipping'=>'flat.flat','payment'=>'cod.cod']];
$preview = $model->process($post,false);
verify($preview['total']==='$25.5' && isset($preview['methods']['payment']['cod.cod']),'native COD and flat shipping including tax');
verify($r->get('cart')===$s && $s->zone===0 && !isset($s->data['shipping_method']),'cart, tax and checkout session restored');
$post['signature']=$preview['signature'];
$post['delivery']['zone_id']='3';
verify($model->process($post,false)['total']==='$25','address changes tax');
$config->set('shipping_flat_geo_zone_id',1);
verify(empty($model->process($post,false)['signature']),'unavailable shipping blocks confirmation');
try { $model->process($post,true); verify(false,'stale rate'); }
catch (DomainException) { verify(!$s->order,'stale delivery rejected'); }
$post['delivery']['zone_id']='2';
verify($model->process($post,true)['order_id']===42 && $s->order['shipping_method']['code']==='flat.flat' &&
	$s->order['payment_method']['code']==='cod.cod' && $s->order['total']===25.5,'selected methods and total persisted');
